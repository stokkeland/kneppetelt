<?php

declare(strict_types=1);

namespace Kneppetelt\Sharing;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Session;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Url;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Outgoing share links. See docs/design.md.
 *
 * Modes:
 *  - guest:  each recipient has an account and must sign in (with MFA) as that account
 *  - token:  each recipient gets a personal, unguessable link (optionally confirmed by an emailed code)
 *  - public: one link for anyone who has it (optionally with a passphrase)
 *
 * Sensitive content may only be shared in guest mode, with shorter lifetimes
 * and a per-recipient download limit, and its emails name no files.
 * Tokens are 256-bit; only keyed hashes are used for lookup. An encrypted copy
 * lets the sender copy a link again, and is erased when the link ends.
 */
final class LinkService
{
    public const MAX_RECIPIENTS = 2000;

    /** A started download that never finished is considered aborted after this long. */
    private const STALE_START_SECONDS = 3600;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly SpaceRepository $spaces,
        private readonly FileService $files,
        private readonly UserRepository $users,
        private readonly Mailer $mailer,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly Url $url,
    ) {
    }

    /**
     * Lifetime and limit rules for a classification.
     *
     * @return array{defaultDays: int, maxDays: int, perRecipient: ?int}
     */
    public function rules(bool $sensitive): array
    {
        return $sensitive
            ? [
                'defaultDays' => (int) $this->settings->get('links.sensitive_default_ttl_days', 7),
                'maxDays' => (int) $this->settings->get('links.sensitive_max_ttl_days', 30),
                'perRecipient' => (int) $this->settings->get('links.sensitive_max_downloads_per_recipient', 5),
            ]
            : [
                'defaultDays' => (int) $this->settings->get('links.default_ttl_days', 30),
                'maxDays' => (int) $this->settings->get('links.max_ttl_days', 365),
                'perRecipient' => null,
            ];
    }

    /**
     * Creates a link and queues its emails.
     *
     * @param list<Item> $items files, all in one space
     * @param array{mode: string, title: string, message: string, expires_days: string, max_total: string,
     *     max_per_window: string, window_hours: string, max_per_recipient: string, verify_email: bool,
     *     passphrase: string, notify: bool, emails: string, recipient_list: string, users: string, guest_lists: list<string>} $in
     * @return array{link: ShareLink, publicUrl: ?string}
     */
    public function create(User $creator, array $items, array $in, Actor $actor): array
    {
        if ($items === [] || count($items) > 500) {
            throw new UserError('share.error.no_items');
        }
        $space = $this->spaces->find($items[0]->spaceId) ?? throw new UserError('files.error.not_found');
        $sensitive = false;
        foreach ($items as $item) {
            if ($item->isFolder || $item->isDeleted() || $item->spaceId !== $space->id) {
                throw new UserError('share.error.files_only');
            }
            if (!$this->files->policy()->can($creator, Policy::SHARE, $space, $item)) {
                throw new UserError('files.error.forbidden');
            }
            if (!$item->isReleased()) {
                throw new UserError('files.error.not_scanned');
            }
            $sensitive = $sensitive || $this->files->isSensitive($item, $space);
        }

        $mode = $in['mode'];
        if (!in_array($mode, ['guest', 'token', 'public'], true)) {
            throw new UserError('share.error.mode');
        }
        if ($sensitive && $mode !== 'guest') {
            throw new UserError('share.error.sensitive_needs_guest');
        }

        $rules = $this->rules($sensitive);
        $days = $in['expires_days'] === '' ? $rules['defaultDays'] : (int) $in['expires_days'];
        if ($days < 1 || $days > $rules['maxDays']) {
            throw new UserError('share.error.days', ['max' => $rules['maxDays']]);
        }
        $maxTotal = self::optionalLimit($in['max_total']);
        $perWindow = self::optionalLimit($in['max_per_window']);
        $windowHours = self::optionalLimit($in['window_hours']);
        if (($perWindow === null) !== ($windowHours === null)) {
            throw new UserError('share.error.window');
        }
        $perRecipient = self::optionalLimit($in['max_per_recipient']);
        if ($rules['perRecipient'] !== null) {
            // Sensitive: the setting is both the default and the maximum.
            $perRecipient = min($perRecipient ?? $rules['perRecipient'], $rules['perRecipient']);
        }

        $title = trim($in['title']);
        if ($title === '' || mb_strlen($title) > 200) {
            throw new UserError('share.error.title');
        }
        $message = trim($in['message']);
        if (mb_strlen($message) > 5000) {
            throw new UserError('share.error.message');
        }

        $passphraseHash = null;
        if ($mode === 'public' && $in['passphrase'] !== '') {
            if (mb_strlen($in['passphrase']) < 8) {
                throw new UserError('share.error.passphrase');
            }
            $passphraseHash = (new Passwords())->hash($in['passphrase']);
        }

        $recipients = match ($mode) {
            'guest' => $this->accountRecipients($in['users'], $in['guest_lists']),
            'token' => $this->emailRecipients($in['emails'], $in['recipient_list']),
            default => [],
        };
        if ($mode !== 'public' && $recipients === []) {
            throw new UserError('share.error.no_recipients');
        }
        if (count($recipients) > self::MAX_RECIPIENTS) {
            throw new UserError('share.error.too_many_recipients', ['max' => self::MAX_RECIPIENTS]);
        }

        $publicToken = $mode === 'public' ? Crypto::token() : null;
        $uuid = Crypto::uuid();
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $days * 86400);

        $this->db->transaction(function () use (
            $uuid,
            $space,
            $creator,
            $mode,
            $sensitive,
            $title,
            $message,
            $expiresAt,
            $maxTotal,
            $perWindow,
            $windowHours,
            $perRecipient,
            $in,
            $publicToken,
            $passphraseHash,
            $items
        ): void {
            $this->db->execute(
                'INSERT INTO share_links (uuid, space_id, created_by, mode, classification, title, message, expires_at,
                    max_downloads_total, max_downloads_per_window, window_seconds, max_downloads_per_recipient, verify_email,
                    public_token_hash, public_token_enc, passphrase_hash, notify_on_download, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    $uuid, $space->id, $creator->id, $mode, $sensitive ? 'sensitive' : 'standard', $title,
                    $message === '' ? null : $message, $expiresAt, $maxTotal, $perWindow,
                    $windowHours === null ? null : $windowHours * 3600, $perRecipient,
                    (int) ($mode === 'token' && $in['verify_email']),
                    $publicToken === null ? null : $this->tokenHash($publicToken),
                    $publicToken === null ? null : $this->sealToken($publicToken),
                    $passphraseHash, (int) $in['notify'],
                ],
            );
            $linkId = (int) $this->db->pdo()->lastInsertId();
            foreach ($items as $item) {
                $this->db->execute('INSERT INTO share_link_items (link_id, item_id) VALUES (?, ?)', [$linkId, $item->id]);
            }
        });

        $link = $this->findByUuid($uuid) ?? throw new \RuntimeException('Link insert failed.');
        foreach ($recipients as $recipient) {
            $token = $this->addRecipient($link, $recipient);
            $this->sendInvitation($link, $creator, $recipient + ['token' => $token], $items);
        }

        $this->audit->record($actor, 'share_link.create', 'share_link', $uuid, [
            'mode' => $mode, 'classification' => $link->classification, 'space' => $space->slug,
            'files' => array_map(static fn (Item $i): string => $i->name, $items),
            'recipients' => count($recipients), 'expires_at' => $expiresAt,
        ]);

        return ['link' => $link, 'publicUrl' => $publicToken === null ? null : $this->url->absolute('/s/' . $publicToken)];
    }

    public function find(int $id): ?ShareLink
    {
        $row = $this->db->fetchOne('SELECT * FROM share_links WHERE id = ?', [$id]);

        return $row === null ? null : ShareLink::fromRow($row);
    }

    public function findByUuid(string $uuid): ?ShareLink
    {
        $row = $this->db->fetchOne('SELECT * FROM share_links WHERE uuid = ?', [$uuid]);

        return $row === null ? null : ShareLink::fromRow($row);
    }

    /**
     * Finds what a /s/{token} URL points to: a recipient's personal link, or a public link.
     *
     * @return array{link: ShareLink, recipient: array<string, mixed>|null}|null
     */
    public function resolve(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $hash = $this->tokenHash($token);
        $recipient = $this->db->fetchOne('SELECT * FROM share_recipients WHERE token_hash = ?', [$hash]);
        if ($recipient !== null) {
            $link = $this->find((int) $recipient['link_id']);

            return $link === null ? null : ['link' => $link, 'recipient' => $recipient];
        }
        $row = $this->db->fetchOne("SELECT * FROM share_links WHERE public_token_hash = ? AND mode = 'public'", [$hash]);

        return $row === null ? null : ['link' => ShareLink::fromRow($row), 'recipient' => null];
    }

    /** @return list<Item> files still offered by the link */
    public function items(ShareLink $link): array
    {
        $rows = $this->db->fetchAll(
            'SELECT i.* FROM share_link_items li JOIN items i ON i.id = li.item_id
             WHERE li.link_id = ? AND li.removed_at IS NULL AND i.deleted_at IS NULL ORDER BY i.name',
            [$link->id],
        );

        return array_map(Item::fromRow(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function recipients(ShareLink $link): array
    {
        return $this->db->fetchAll('SELECT * FROM share_recipients WHERE link_id = ? ORDER BY email', [$link->id]);
    }

    /**
     * The URL of a link (public) or of one recipient's personal link, if it can still be shown.
     *
     * @param array<string, mixed>|null $recipient
     */
    public function urlFor(ShareLink $link, ?array $recipient = null): ?string
    {
        $sealed = $recipient === null ? $link->publicTokenEnc : ($recipient['token_enc'] ?? null);
        if (!is_string($sealed) || !$link->isLive()) {
            return null;
        }
        try {
            return $this->url->absolute('/s/' . $this->crypto->decrypt($sealed, 'share-token'));
        } catch (\RuntimeException) {
            return null;
        }
    }

    // --- Access by recipients --------------------------------------------------

    /**
     * Whether $user (or an anonymous visitor) may use this link right now.
     * Returns null when allowed, or the reason it is not:
     * "gone" (ended, expired, revoked), "login", "wrong_account", "verify", "passphrase".
     *
     * @param array<string, mixed>|null $recipient
     */
    public function gate(ShareLink $link, ?array $recipient, ?User $user, Session $session): ?string
    {
        if (!$link->isLive() || ($recipient !== null && $recipient['revoked_at'] !== null)) {
            return 'gone';
        }
        if ($link->mode === 'guest') {
            if ($recipient === null) {
                return 'gone';
            }
            if ($user === null) {
                return 'login';
            }

            return (int) $recipient['user_id'] === $user->id ? null : 'wrong_account';
        }
        if ($link->mode === 'token' && $link->verifyEmail && $recipient !== null) {
            return $this->isVerified($recipient, $session) ? null : 'verify';
        }
        if ($link->mode === 'public' && $link->passphraseHash !== null) {
            $unlocked = $session->get('link_unlocked');

            return is_array($unlocked) && in_array($link->uuid, $unlocked, true) ? null : 'passphrase';
        }

        return null;
    }

    /**
     * Whether this browser session confirmed the recipient's address. Used for share
     * links and for upload requests: a recipient is told apart by uuid.
     *
     * @param array<string, mixed> $recipient
     */
    public function isVerified(array $recipient, Session $session): bool
    {
        $state = $session->get('link_verify');

        return is_array($state) && ($state[(string) $recipient['uuid']]['ok'] ?? false) === true;
    }

    /**
     * Whether a code was sent to the recipient in this browser session.
     *
     * @param array<string, mixed> $recipient
     */
    public function isCodeSent(array $recipient, Session $session): bool
    {
        $state = $session->get('link_verify');

        return is_array($state) && isset($state[(string) $recipient['uuid']]);
    }

    /**
     * Emails a confirmation code to a token recipient (verify_email links and requests).
     *
     * @param array<string, mixed> $recipient
     */
    public function sendVerifyCode(array $recipient, Session $session): void
    {
        $code = Crypto::numericCode(6);
        $state = (array) $session->get('link_verify', []);
        $state[(string) $recipient['uuid']] = [
            'hash' => $this->crypto->hash($code, 'link-verify:' . $recipient['uuid']),
            'expires' => time() + 600,
            'attempts' => 0,
            'ok' => false,
        ];
        $session->set('link_verify', $state);
        $this->mailer->sendNow((string) $recipient['email'], $recipient['name'] === null ? null : (string) $recipient['name'], 'link_code', [
            'code' => $code,
            'minutes' => 10,
        ]);
    }

    /** "k***@example.com": enough to recognise, not enough to harvest. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    /** @param array<string, mixed> $recipient */
    public function checkVerifyCode(array $recipient, string $code, Session $session): bool
    {
        $state = (array) $session->get('link_verify', []);
        $entry = $state[(string) $recipient['uuid']] ?? null;
        if (!is_array($entry) || ($entry['expires'] ?? 0) < time() || ($entry['attempts'] ?? 9) >= 5) {
            return false;
        }
        $entry['attempts']++;
        $digits = preg_replace('/\D/', '', $code) ?? '';
        $entry['ok'] = hash_equals((string) $entry['hash'], $this->crypto->hash($digits, 'link-verify:' . $recipient['uuid']));
        $state[(string) $recipient['uuid']] = $entry;
        $session->set('link_verify', $state);

        return $entry['ok'];
    }

    public function checkPassphrase(ShareLink $link, string $passphrase, Session $session): bool
    {
        if ($link->passphraseHash === null || !(new Passwords())->verify($passphrase, $link->passphraseHash)) {
            return false;
        }
        $unlocked = (array) $session->get('link_unlocked', []);
        $unlocked[] = $link->uuid;
        $session->set('link_unlocked', array_values(array_unique($unlocked)));

        return true;
    }

    /**
     * Records that the landing page was opened.
     *
     * @param array<string, mixed>|null $recipient
     */
    public function recordView(ShareLink $link, ?array $recipient, Request $request): void
    {
        $this->event($link, $recipient, null, 'view', 'completed', $request);
        if ($recipient !== null) {
            $this->db->execute('UPDATE share_recipients SET last_access_at = UTC_TIMESTAMP() WHERE id = ?', [$recipient['id']]);
        }
    }

    /**
     * Reserves a download against the link's limits. Returns the access-event id
     * to pass to finishDownload(). Throws UserError 'share.error.limit' when a
     * limit is reached. Limits are checked under a row lock, so parallel
     * downloads cannot exceed them.
         * @param array<string, mixed>|null $recipient
     */
    public function startDownload(ShareLink $link, ?array $recipient, Item $item, Request $request): int
    {
        return $this->db->transaction(function () use ($link, $recipient, $item, $request): int {
            $this->db->fetchOne('SELECT id FROM share_links WHERE id = ? FOR UPDATE', [$link->id]);
            $counted = "kind = 'download' AND (status = 'completed' OR (status = 'started' AND created_at > UTC_TIMESTAMP() - INTERVAL "
                . self::STALE_START_SECONDS . ' SECOND))';

            if ($link->maxTotal !== null && $this->count("link_id = ? AND {$counted}", [$link->id]) >= $link->maxTotal) {
                throw new UserError('share.error.limit');
            }
            if (
                $link->maxPerWindow !== null && $link->windowSeconds !== null && $this->count(
                    "link_id = ? AND {$counted} AND created_at > UTC_TIMESTAMP() - INTERVAL ? SECOND",
                    [$link->id, $link->windowSeconds],
                ) >= $link->maxPerWindow
            ) {
                throw new UserError('share.error.window_limit');
            }
            if (
                $recipient !== null && $link->maxPerRecipient !== null
                && $this->count("recipient_id = ? AND {$counted}", [$recipient['id']]) >= $link->maxPerRecipient
            ) {
                throw new UserError('share.error.limit');
            }

            return $this->event($link, $recipient, $item, 'download', 'started', $request);
        });
    }

    /**
     * Marks a download finished or aborted, and sends the "downloaded" notice if wanted.
     *
     * @param array<string, mixed>|null $recipient
     */
    public function finishDownload(int $eventId, bool $completed, int $bytes, ShareLink $link, ?array $recipient, Item $item): void
    {
        $this->db->execute(
            'UPDATE access_events SET status = ?, bytes = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$completed ? 'completed' : 'aborted', $bytes, $eventId],
        );
        if (!$completed) {
            return;
        }

        if ($recipient !== null) {
            $this->db->execute('UPDATE share_recipients SET download_count = download_count + 1 WHERE id = ?', [$recipient['id']]);
        }
        if ($link->maxTotal !== null && $this->count("link_id = ? AND kind = 'download' AND status = 'completed'", [$link->id]) >= $link->maxTotal) {
            $this->end($link, 'limit_reached');
        }
        if ($link->notifyOnDownload) {
            $creator = $this->users->find($link->createdBy);
            if ($creator !== null && $creator->isActive()) {
                $this->mailer->queue($creator->email, $creator->displayName, 'link_downloaded', [
                    'title' => $link->title,
                    'fileName' => $item->name,
                    'who' => $recipient === null ? '' : (string) $recipient['email'],
                    'link' => $this->url->absolute('/app/links/' . $link->uuid),
                ]);
            }
        }
    }

    /**
     * Links shared with $user (guest-mode recipients), still usable.
     *
     * @return list<array{link: ShareLink, recipient: array<string, mixed>, url: ?string}>
     */
    public function sharedWith(User $user): array
    {
        $rows = $this->db->fetchAll(
            'SELECT l.*, r.id AS r_id FROM share_recipients r JOIN share_links l ON l.id = r.link_id
             WHERE r.user_id = ? AND r.revoked_at IS NULL AND l.ended_at IS NULL AND l.expires_at > UTC_TIMESTAMP()
             ORDER BY l.created_at DESC LIMIT 500',
            [$user->id],
        );
        $out = [];
        foreach ($rows as $row) {
            $link = ShareLink::fromRow($row);
            $recipient = $this->db->fetchOne('SELECT * FROM share_recipients WHERE id = ?', [$row['r_id']]);
            if ($recipient !== null) {
                $out[] = ['link' => $link, 'recipient' => $recipient, 'url' => $this->urlFor($link, $recipient)];
            }
        }

        return $out;
    }

    // --- Management by staff ----------------------------------------------------

    /** The creator, an admin, or a manager of the link's space may manage a link. */
    public function canManage(User $user, ShareLink $link): bool
    {
        if ($user->isAdmin() || $link->createdBy === $user->id) {
            return true;
        }
        $space = $this->spaces->find($link->spaceId);

        return $space !== null && $this->files->policy()->can($user, Policy::MANAGE_LINKS, $space, null);
    }

    /**
     * Links $user created, or (with $all) every link they may manage.
     *
     * @return list<array{link: ShareLink, recipients: int, downloads: int, creator: string, space: string}>
     */
    public function listFor(User $user, bool $all): array
    {
        $rows = $this->db->fetchAll(
            "SELECT l.*, s.name AS space_name, u.email AS creator_email,
                    (SELECT COUNT(*) FROM share_recipients r WHERE r.link_id = l.id) AS recipient_count,
                    (SELECT COUNT(*) FROM access_events e WHERE e.link_id = l.id AND e.kind = 'download' AND e.status = 'completed') AS download_count
             FROM share_links l JOIN spaces s ON s.id = l.space_id JOIN users u ON u.id = l.created_by"
            . ($all ? '' : ' WHERE l.created_by = ?')
            . ' ORDER BY l.created_at DESC LIMIT 1000',
            $all ? [] : [$user->id],
        );
        $out = [];
        foreach ($rows as $row) {
            $link = ShareLink::fromRow($row);
            if ($all && !$this->canManage($user, $link)) {
                continue;
            }
            $out[] = [
                'link' => $link,
                'recipients' => (int) $row['recipient_count'],
                'downloads' => (int) $row['download_count'],
                'creator' => (string) $row['creator_email'],
                'space' => (string) $row['space_name'],
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> the link's views and downloads, newest first */
    public function accessLog(ShareLink $link): array
    {
        return $this->db->fetchAll(
            'SELECT e.*, r.email, i.name AS item_name FROM access_events e
             LEFT JOIN share_recipients r ON r.id = e.recipient_id LEFT JOIN items i ON i.id = e.item_id
             WHERE e.link_id = ? ORDER BY e.id DESC LIMIT 500',
            [$link->id],
        );
    }

    public function revoke(User $user, ShareLink $link, Actor $actor): void
    {
        $this->assertManage($user, $link);
        if ($link->endedAt === null) {
            $this->end($link, 'revoked');
            $this->audit->record($actor, 'share_link.revoke', 'share_link', $link->uuid);
        }
    }

    public function revokeRecipient(User $user, ShareLink $link, string $recipientUuid, Actor $actor): void
    {
        $this->assertManage($user, $link);
        $recipient = $this->recipientOf($link, $recipientUuid);
        $this->db->execute('UPDATE share_recipients SET revoked_at = UTC_TIMESTAMP(), token_enc = NULL WHERE id = ?', [$recipient['id']]);
        $this->audit->record($actor, 'share_link.recipient_revoke', 'share_link', $link->uuid, ['email' => $recipient['email']]);
    }

    /** Moves the expiry to $days from now, within the classification's maximum. */
    public function extend(User $user, ShareLink $link, int $days, Actor $actor): void
    {
        $this->assertManage($user, $link);
        if ($link->endedReason !== null && $link->endedReason !== 'expired') {
            throw new UserError('share.error.ended');
        }
        $rules = $this->rules($link->isSensitive());
        $maxEnd = strtotime($link->createdAt . ' UTC') + $rules['maxDays'] * 86400;
        $newEnd = min(time() + max(1, $days) * 86400, $maxEnd);
        if ($newEnd <= time()) {
            throw new UserError('share.error.days', ['max' => $rules['maxDays']]);
        }
        $this->db->execute(
            'UPDATE share_links SET expires_at = FROM_UNIXTIME(?), ended_at = NULL, ended_reason = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$newEnd, $link->id],
        );
        $this->audit->record($actor, 'share_link.extend', 'share_link', $link->uuid, ['expires_at' => gmdate('Y-m-d H:i:s', $newEnd)]);
    }

    /** Sends a recipient their email again (a new link: the old one stops working). */
    public function resend(User $user, ShareLink $link, string $recipientUuid, Actor $actor): void
    {
        $this->assertManage($user, $link);
        if (!$link->isLive()) {
            throw new UserError('share.error.ended');
        }
        $recipient = $this->recipientOf($link, $recipientUuid);
        $token = Crypto::token();
        $this->db->execute(
            'UPDATE share_recipients SET token_hash = ?, token_enc = ?, revoked_at = NULL WHERE id = ?',
            [$this->tokenHash($token), $this->storeRetrievable() ? $this->sealToken($token) : null, $recipient['id']],
        );
        $creator = $this->users->find($link->createdBy) ?? $user;
        $this->sendInvitation($link, $creator, [
            'email' => (string) $recipient['email'],
            'name' => $recipient['name'] === null ? null : (string) $recipient['name'],
            'user_id' => $recipient['user_id'] === null ? null : (int) $recipient['user_id'],
            'token' => $token,
        ], $this->items($link));
        $this->audit->record($actor, 'share_link.resend', 'share_link', $link->uuid, ['email' => $recipient['email']]);
    }

    // --- Reacting to file changes and time ------------------------------------

    /**
     * Called by FileService. $reason "deleted": the files leave every link (a link
     * with no files left ends). "sensitive": token and public links offering them
     * end at once (sensitive content needs guest mode).
     *
     * @param list<int> $itemIds
     */
    public function itemsChanged(array $itemIds, string $reason): void
    {
        if ($itemIds === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($itemIds), '?'));
        $links = $this->db->fetchAll(
            "SELECT DISTINCT l.* FROM share_link_items li JOIN share_links l ON l.id = li.link_id
             WHERE li.item_id IN ({$marks}) AND li.removed_at IS NULL AND l.ended_at IS NULL",
            $itemIds,
        );

        foreach ($links as $row) {
            $link = ShareLink::fromRow($row);
            if ($reason === 'sensitive') {
                if ($link->mode !== 'guest') {
                    $this->end($link, 'items_removed');
                    $this->notifyEnded($link);
                }
                continue;
            }
            $this->db->execute(
                "UPDATE share_link_items SET removed_at = UTC_TIMESTAMP() WHERE link_id = ? AND item_id IN ({$marks})",
                [$link->id, ...$itemIds],
            );
            if ($this->items($link) === []) {
                $this->end($link, 'items_removed');
                $this->notifyEnded($link);
            }
        }
    }

    /** A space became sensitive: its token and public links end at once. */
    public function spaceBecameSensitive(Space $space): void
    {
        $rows = $this->db->fetchAll("SELECT * FROM share_links WHERE space_id = ? AND mode <> 'guest' AND ended_at IS NULL", [$space->id]);
        foreach ($rows as $row) {
            $link = ShareLink::fromRow($row);
            $this->end($link, 'items_removed');
            $this->notifyEnded($link);
        }
    }

    /**
     * Run by cron: ends expired links, erases token copies of ended links, and
     * marks downloads that never finished as aborted. Returns links ended.
     */
    public function expireDue(): int
    {
        $ended = $this->db->execute(
            "UPDATE share_links SET ended_at = UTC_TIMESTAMP(), ended_reason = 'expired', public_token_enc = NULL, updated_at = UTC_TIMESTAMP()
             WHERE ended_at IS NULL AND expires_at <= UTC_TIMESTAMP()",
        );
        $this->db->execute(
            'UPDATE share_recipients r JOIN share_links l ON l.id = r.link_id SET r.token_enc = NULL
             WHERE l.ended_at IS NOT NULL AND r.token_enc IS NOT NULL',
        );
        $this->db->execute(
            "UPDATE access_events SET status = 'aborted', updated_at = UTC_TIMESTAMP()
             WHERE status = 'started' AND created_at < UTC_TIMESTAMP() - INTERVAL " . self::STALE_START_SECONDS . ' SECOND',
        );

        return $ended;
    }

    /** Deletes access events older than $days (cron). */
    public function purgeEvents(int $days): int
    {
        return $this->db->execute('DELETE FROM access_events WHERE created_at < UTC_TIMESTAMP() - INTERVAL ? DAY', [max(30, $days)]);
    }

    // --- Internals ----------------------------------------------------------------

    /**
     * Guest-mode recipients: existing accounts (guests or staff), by email, plus guest lists.
     *
     * @param list<string> $guestLists
     * @return list<array{email: string, name: ?string, user_id: ?int}>
     */
    private function accountRecipients(string $emails, array $guestLists): array
    {
        $out = [];
        foreach (self::splitEmails($emails) as $email) {
            $user = $this->users->findByEmail($email);
            if ($user === null || $user->status === 'disabled') {
                throw new UserError('share.error.no_account', ['email' => $email]);
            }
            $out[$user->email] = ['email' => $user->email, 'name' => $user->displayName, 'user_id' => $user->id];
        }
        foreach ($guestLists as $uuid) {
            $rows = $this->db->fetchAll(
                "SELECT u.id, u.email, u.display_name FROM guest_lists g JOIN guest_list_members m ON m.list_id = g.id
                 JOIN users u ON u.id = m.user_id AND u.status <> 'disabled' WHERE g.uuid = ?",
                [$uuid],
            );
            foreach ($rows as $row) {
                $out[(string) $row['email']] = [
                    'email' => (string) $row['email'],
                    'name' => $row['display_name'] === null ? null : (string) $row['display_name'],
                    'user_id' => (int) $row['id'],
                ];
            }
        }

        return array_values($out);
    }

    /**
     * Token-mode recipients: plain addresses, plus a recipient list.
     *
     * @return list<array{email: string, name: ?string, user_id: ?int}>
     */
    private function emailRecipients(string $emails, string $listUuid): array
    {
        $out = [];
        foreach (self::splitEmails($emails) as $email) {
            $out[$email] = ['email' => $email, 'name' => null, 'user_id' => null];
        }
        if ($listUuid !== '') {
            $rows = $this->db->fetchAll(
                'SELECT e.email, e.name FROM recipient_lists l JOIN recipient_list_entries e ON e.list_id = l.id WHERE l.uuid = ?',
                [$listUuid],
            );
            foreach ($rows as $row) {
                $out[(string) $row['email']] = [
                    'email' => (string) $row['email'],
                    'name' => $row['name'] === null ? null : (string) $row['name'],
                    'user_id' => null,
                ];
            }
        }

        return array_values($out);
    }

    /** @return list<string> lower-case, valid, unique addresses; throws on an invalid one */
    public static function splitEmails(string $text): array
    {
        $emails = [];
        foreach (preg_split('/[\s,;]+/', $text) ?: [] as $email) {
            $email = mb_strtolower(trim($email, " \t<>\"'"));
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new UserError('share.error.email', ['email' => mb_substr($email, 0, 100)]);
            }
            $emails[$email] = true;
        }

        return array_keys($emails);
    }

    /** @param array{email: string, name: ?string, user_id: ?int} $recipient */
    private function addRecipient(ShareLink $link, array $recipient): string
    {
        $token = Crypto::token();
        $this->db->execute(
            'INSERT INTO share_recipients (uuid, link_id, user_id, email, name, token_hash, token_enc, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [Crypto::uuid(), $link->id, $recipient['user_id'], $recipient['email'], $recipient['name'],
                $this->tokenHash($token), $this->storeRetrievable() ? $this->sealToken($token) : null],
        );

        return $token;
    }

    /**
     * @param array{email: string, name: ?string, user_id: ?int, token: string} $recipient
     * @param list<Item> $items
     */
    private function sendInvitation(ShareLink $link, User $creator, array $recipient, array $items): void
    {
        $zone = null;
        if ($recipient['user_id'] !== null) {
            $zone = $this->users->find($recipient['user_id'])?->timezone;
        }
        $this->mailer->queue($recipient['email'], $recipient['name'], $link->mode === 'guest' ? 'share_guest' : 'share_token', [
            'sender' => $creator->name(),
            'sensitive' => $link->isSensitive(),
            'title' => $link->isSensitive() ? '' : $link->title,
            'shareMessage' => $link->isSensitive() ? '' : (string) $link->message,
            'files' => $link->isSensitive() ? [] : array_map(static fn (Item $i): string => $i->name, $items),
            'expires' => self::formatTime($link->expiresAt, $zone),
            'link' => $this->url->absolute('/s/' . $recipient['token']),
        ]);
    }

    private function notifyEnded(ShareLink $link): void
    {
        $creator = $this->users->find($link->createdBy);
        if ($creator !== null && $creator->isActive()) {
            $this->mailer->queue($creator->email, $creator->displayName, 'link_ended', [
                'title' => $link->title,
                'link' => $this->url->absolute('/app/links/' . $link->uuid),
            ]);
        }
    }

    private function end(ShareLink $link, string $reason): void
    {
        $this->db->execute(
            'UPDATE share_links SET ended_at = UTC_TIMESTAMP(), ended_reason = ?, public_token_enc = NULL, updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND ended_at IS NULL',
            [$reason, $link->id],
        );
        $this->db->execute('UPDATE share_recipients SET token_enc = NULL WHERE link_id = ?', [$link->id]);
    }

    /** @param array<string, mixed>|null $recipient */
    private function event(ShareLink $link, ?array $recipient, ?Item $item, string $kind, string $status, Request $request): int
    {
        $agent = $request->header('User-Agent');
        $this->db->execute(
            'INSERT INTO access_events (link_id, recipient_id, item_id, kind, status, ip, user_agent, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$link->id, $recipient['id'] ?? null, $item?->id, $kind, $status, SessionManager::clientIp($request),
                $agent === null ? null : mb_substr($agent, 0, 255)],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param list<int|string> $params */
    private function count(string $where, array $params): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM access_events WHERE {$where}", $params);
    }

    /** @return array<string, mixed> */
    private function recipientOf(ShareLink $link, string $uuid): array
    {
        return $this->db->fetchOne('SELECT * FROM share_recipients WHERE uuid = ? AND link_id = ?', [$uuid, $link->id])
            ?? throw new UserError('share.error.no_recipient');
    }

    private function assertManage(User $user, ShareLink $link): void
    {
        if (!$this->canManage($user, $link)) {
            throw new UserError('files.error.forbidden');
        }
    }

    private function tokenHash(string $token): string
    {
        return $this->crypto->hash($token, 'share-token');
    }

    private function sealToken(string $token): string
    {
        return $this->crypto->encrypt($token, 'share-token');
    }

    private function storeRetrievable(): bool
    {
        return (bool) $this->settings->get('links.store_retrievable_tokens', true);
    }

    private static function optionalLimit(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) === false) {
            throw new UserError('share.error.limit_value');
        }

        return (int) $value;
    }

    /** "2026-12-31 17:00 CET" in $zone, or "... UTC" when the recipient's zone is unknown. */
    public static function formatTime(string $utc, ?string $zone): string
    {
        $time = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        try {
            if ($zone !== null && $zone !== '') {
                return $time->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i T');
            }
        } catch (\Exception) {
            // Fall back to UTC below.
        }

        return $time->format('Y-m-d H:i') . ' UTC';
    }
}

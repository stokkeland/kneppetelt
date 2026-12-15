<?php

declare(strict_types=1);

namespace Kneppetelt\Receiving;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Session;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Url;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Receiving files from outside: upload requests into inbox spaces.
 * See docs/design.md.
 *
 * Modes mirror share links: guest (uploaders sign in), token (a personal link
 * each), public (one link for anyone). Sensitive inboxes allow guest mode only.
 * Every request gets its own folder in the inbox. Uploaders see only what they
 * uploaded in their own session; they never browse the inbox.
 */
final class ReceivingService
{
    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly SpaceRepository $spaces,
        private readonly ItemRepository $items,
        private readonly FileService $files,
        private readonly UploadService $uploads,
        private readonly UserRepository $users,
        private readonly LinkService $links,
        private readonly Mailer $mailer,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly Url $url,
    ) {
    }

    /**
     * Inbox spaces $user may create requests for.
     *
     * @return list<Space>
     */
    public function inboxesFor(User $user): array
    {
        $out = [];
        foreach ($this->spaces->accessibleBy($user) as $entry) {
            if ($entry['space']->isInbox() && $this->files->policy()->can($user, Policy::UPLOAD, $entry['space'], null)) {
                $out[] = $entry['space'];
            }
        }

        return $out;
    }

    /**
     * Who a request can be for. "public" (one link for anyone) only when the
     * setting uploads.identified_only is off.
     *
     * @return list<string>
     */
    public function modes(): array
    {
        return $this->settings->get('uploads.identified_only', true) ? ['guest', 'token'] : ['guest', 'token', 'public'];
    }

    /**
     * Creates a request, its folder in the inbox, and queues the emails.
     *
     * @param array{space: string, mode: string, title: string, message: string, expires_days: string, max_files: string,
     *     max_total_mb: string, max_file_mb: string, extensions: string, emails: string, users: string, verify_email: bool} $in
     * @return array{request: UploadRequest, publicUrl: ?string}
     */
    public function create(User $creator, array $in, Actor $actor): array
    {
        $space = $this->spaces->findByUuid($in['space']);
        if ($space === null || !$space->isInbox() || !$this->files->policy()->can($creator, Policy::UPLOAD, $space, null)) {
            throw new UserError('request.error.inbox');
        }
        $mode = $in['mode'];
        if (!in_array($mode, ['guest', 'token', 'public'], true)) {
            throw new UserError('share.error.mode');
        }
        if ($space->isSensitive() && $mode !== 'guest') {
            throw new UserError('request.error.sensitive_needs_guest');
        }
        if (!in_array($mode, $this->modes(), true)) {
            throw new UserError('request.error.identified_only');
        }

        $rules = $this->links->rules($space->isSensitive());
        $days = $in['expires_days'] === '' ? $rules['defaultDays'] : (int) $in['expires_days'];
        if ($days < 1 || $days > $rules['maxDays']) {
            throw new UserError('share.error.days', ['max' => $rules['maxDays']]);
        }
        $title = trim($in['title']);
        if ($title === '' || mb_strlen($title) > 200) {
            throw new UserError('share.error.title');
        }
        $message = trim($in['message']);
        if (mb_strlen($message) > 5000) {
            throw new UserError('share.error.message');
        }
        $maxFiles = self::optional($in['max_files']);
        $maxTotal = self::optional($in['max_total_mb']);
        $maxFile = self::optional($in['max_file_mb']);
        $extensions = self::extensions($in['extensions']);

        $recipients = match ($mode) {
            'guest' => $this->accounts($in['users']),
            'token' => array_map(
                static fn (string $e): array => ['email' => $e, 'name' => null, 'user_id' => null],
                LinkService::splitEmails($in['emails']),
            ),
            default => [],
        };
        if ($mode !== 'public' && $recipients === []) {
            throw new UserError('share.error.no_recipients');
        }
        if (count($recipients) > LinkService::MAX_RECIPIENTS) {
            throw new UserError('share.error.too_many_recipients', ['max' => LinkService::MAX_RECIPIENTS]);
        }

        $folder = $this->createRequestFolder($creator, $space, $title, $actor);

        $publicToken = $mode === 'public' ? Crypto::token() : null;
        $uuid = Crypto::uuid();
        $mb = 1024 * 1024;
        $this->db->execute(
            'INSERT INTO upload_requests (uuid, space_id, folder_id, created_by, mode, verify_email, classification, title, message, expires_at,
                max_files, max_bytes_total, max_file_bytes, allowed_extensions, public_token_hash, public_token_enc, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? DAY, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                $uuid, $space->id, $folder->id, $creator->id, $mode, (int) ($mode === 'token' && $in['verify_email']),
                $space->classification, $title, $message === '' ? null : $message, $days,
                $maxFiles, $maxTotal === null ? null : $maxTotal * $mb, $maxFile === null ? null : $maxFile * $mb,
                $extensions === null ? null : implode(',', $extensions),
                $publicToken === null ? null : $this->crypto->hash($publicToken, 'request-token'),
                $publicToken === null ? null : $this->crypto->encrypt($publicToken, 'request-token'),
            ],
        );
        $request = $this->findByUuid($uuid) ?? throw new \RuntimeException('Request insert failed.');

        foreach ($recipients as $recipient) {
            $token = Crypto::token();
            $this->db->execute(
                'INSERT INTO upload_request_recipients (uuid, request_id, user_id, email, name, token_hash, token_enc, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [Crypto::uuid(), $request->id, $recipient['user_id'], $recipient['email'], $recipient['name'],
                    $this->crypto->hash($token, 'request-token'), $this->crypto->encrypt($token, 'request-token')],
            );
            $this->invite($request, $creator, $recipient + ['token' => $token]);
        }

        $this->audit->record($actor, 'upload_request.create', 'upload_request', $uuid, [
            'mode' => $mode, 'verify_email' => $request->verifyEmail, 'space' => $space->slug, 'title' => $title,
            'recipients' => count($recipients),
        ]);

        return ['request' => $request, 'publicUrl' => $publicToken === null ? null : $this->url->absolute('/r/' . $publicToken)];
    }

    public function findByUuid(string $uuid): ?UploadRequest
    {
        $row = $this->db->fetchOne('SELECT * FROM upload_requests WHERE uuid = ?', [$uuid]);

        return $row === null ? null : UploadRequest::fromRow($row);
    }

    /** @return array{request: UploadRequest, recipient: array<string, mixed>|null}|null */
    public function resolve(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $hash = $this->crypto->hash($token, 'request-token');
        $recipient = $this->db->fetchOne('SELECT * FROM upload_request_recipients WHERE token_hash = ?', [$hash]);
        if ($recipient !== null) {
            $row = $this->db->fetchOne('SELECT * FROM upload_requests WHERE id = ?', [$recipient['request_id']]);

            return $row === null ? null : ['request' => UploadRequest::fromRow($row), 'recipient' => $recipient];
        }
        $row = $this->db->fetchOne("SELECT * FROM upload_requests WHERE public_token_hash = ? AND mode = 'public'", [$hash]);

        return $row === null ? null : ['request' => UploadRequest::fromRow($row), 'recipient' => null];
    }

    /**
     * null when $user (or a visitor) may upload now; otherwise "gone", "login",
     * "wrong_account" or "verify" (a code must be confirmed first).
     *
     * @param array<string, mixed>|null $recipient
     */
    public function gate(UploadRequest $request, ?array $recipient, ?User $user, Session $session): ?string
    {
        if (!$request->isLive() || ($recipient !== null && $recipient['revoked_at'] !== null)) {
            return 'gone';
        }
        if ($request->mode === 'guest') {
            if ($recipient === null) {
                return 'gone';
            }
            if ($user === null) {
                return 'login';
            }

            return (int) $recipient['user_id'] === $user->id ? null : 'wrong_account';
        }
        if ($request->mode === 'token' && $request->verifyEmail && ($recipient === null || !$this->links->isVerified($recipient, $session))) {
            return 'verify';
        }

        return null;
    }

    /**
     * Checks a new upload against the request's limits, then starts it.
     *
     * @param array<string, mixed>|null $recipient
     * @return array{upload: string, chunkBytes: int, received: int}
     */
    public function startUpload(UploadRequest $request, ?array $recipient, \Kneppetelt\Files\UploadOwner $owner, string $name, int $size): array
    {
        $this->assertAccepts($request, $name, $size);

        $folder = $request->folderId === null ? null : $this->items->find($request->folderId);
        if ($folder === null || $folder->isDeleted()) {
            throw new UserError('request.error.folder_gone');
        }
        $recipientId = $recipient === null ? null : (int) $recipient['id'];

        return $this->uploads->startForRequest($owner, $request->id, $recipientId, $request->spaceId, $folder->id, $name, $size);
    }

    /**
     * Finishes an upload: limits again (other uploads may have finished meanwhile),
     * scan, store in the request's folder.
     *
     * @param array<string, mixed>|null $recipient
     */
    public function completeUpload(
        UploadRequest $request,
        ?array $recipient,
        ?User $user,
        \Kneppetelt\Files\UploadOwner $owner,
        string $uuid,
        Actor $actor,
    ): Item {
        $space = $this->spaces->find($request->spaceId) ?? throw new UserError('files.error.not_found');
        $folder = $request->folderId === null ? null : $this->items->find($request->folderId);
        if ($folder === null || $folder->isDeleted()) {
            throw new UserError('request.error.folder_gone');
        }

        return $this->uploads->completeWith(
            $owner,
            $uuid,
            function (
                string $path,
                int $size,
                string $sha256,
                string $mime,
                array $scan,
                array $session,
            ) use (
                $request,
                $recipient,
                $user,
                $space,
                $folder,
                $actor,
            ): Item {
                if ((int) $session['request_id'] !== $request->id) {
                    throw new UserError('upload.error.expired');
                }
                $this->assertAccepts($request, (string) $session['name'], $size);

                return $this->files->storeReceived($space, $folder, (string) $session['name'], $path, $size, $sha256, $mime, $scan, [
                    'uploader' => $user?->id, 'requester' => $request->createdBy, 'request' => $request->id,
                    'recipient' => $recipient === null ? null : (int) $recipient['id'],
                ], $actor);
            },
            fn (string $signature) => $this->audit->record($actor, 'item.upload_rejected_infected', 'upload_request', $request->uuid, [
                'signature' => $signature,
            ]),
        );
    }

    /** @param array<string, mixed>|null $recipient */
    public function recordVisit(?array $recipient): void
    {
        if ($recipient !== null) {
            $this->db->execute('UPDATE upload_request_recipients SET last_access_at = UTC_TIMESTAMP() WHERE id = ?', [$recipient['id']]);
        }
    }

    /**
     * Emails the uploader a receipt and tells the requester, for the files
     * uploaded in this visit.
     *
     * @param list<string> $itemUuids
     */
    public function finishVisit(UploadRequest $request, ?string $receiptEmail, array $itemUuids): int
    {
        $items = [];
        foreach ($itemUuids as $uuid) {
            $item = $this->items->findByUuid($uuid);
            if ($item !== null && $item->receivedViaRequest === $request->id && !$item->isDeleted()) {
                $items[] = $item;
            }
        }
        if ($items === []) {
            return 0;
        }

        $list = array_map(static fn (Item $i): array => ['name' => $i->name, 'size' => $i->size, 'sha256' => (string) $i->sha256], $items);
        if ($receiptEmail !== null && filter_var($receiptEmail, FILTER_VALIDATE_EMAIL) !== false) {
            $this->mailer->queue($receiptEmail, null, 'upload_receipt', ['title' => $request->title, 'files' => $list]);
        }
        $this->notifyRequester($request, $items);

        return count($items);
    }

    /**
     * Run by cron: tells requesters about files received more than 15 minutes
     * ago that nobody reported yet (the uploader closed the page without finishing).
     */
    public function notifyPending(): int
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM items WHERE received_via_request_id IS NOT NULL AND received_notified_at IS NULL AND deleted_at IS NULL
             AND created_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE ORDER BY received_via_request_id LIMIT 2000',
        );
        $byRequest = [];
        foreach ($rows as $row) {
            $byRequest[(int) $row['received_via_request_id']][] = Item::fromRow($row);
        }
        foreach ($byRequest as $requestId => $items) {
            $row = $this->db->fetchOne('SELECT * FROM upload_requests WHERE id = ?', [$requestId]);
            if ($row !== null) {
                $this->notifyRequester(UploadRequest::fromRow($row), $items);
            }
        }

        return count($rows);
    }

    /** @return list<Item> files received through a request */
    public function received(UploadRequest $request): array
    {
        return array_map(Item::fromRow(...), $this->db->fetchAll(
            'SELECT * FROM items WHERE received_via_request_id = ? AND deleted_at IS NULL ORDER BY created_at DESC',
            [$request->id],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function recipients(UploadRequest $request): array
    {
        return $this->db->fetchAll('SELECT * FROM upload_request_recipients WHERE request_id = ? ORDER BY email', [$request->id]);
    }

    /** @param array<string, mixed>|null $recipient */
    public function urlFor(UploadRequest $request, ?array $recipient = null): ?string
    {
        $sealed = $recipient === null ? $request->publicTokenEnc : ($recipient['token_enc'] ?? null);
        if (!is_string($sealed) || !$request->isLive()) {
            return null;
        }

        return $this->url->absolute('/r/' . $this->crypto->decrypt($sealed, 'request-token'));
    }

    public function canManage(User $user, UploadRequest $request): bool
    {
        if ($user->isAdmin() || $request->createdBy === $user->id) {
            return true;
        }
        $space = $this->spaces->find($request->spaceId);

        return $space !== null && $this->files->policy()->can($user, Policy::MANAGE_LINKS, $space, null);
    }

    /**
     * Requests $user created (or with $all, every one they may manage).
     *
     * @return list<array{request: UploadRequest, files: int, space: string}>
     */
    public function listFor(User $user, bool $all): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.*, s.name AS space_name,
                    (SELECT COUNT(*) FROM items i WHERE i.received_via_request_id = r.id AND i.deleted_at IS NULL) AS file_count
             FROM upload_requests r JOIN spaces s ON s.id = r.space_id'
            . ($all ? '' : ' WHERE r.created_by = ?') . ' ORDER BY r.created_at DESC LIMIT 1000',
            $all ? [] : [$user->id],
        );
        $out = [];
        foreach ($rows as $row) {
            $request = UploadRequest::fromRow($row);
            if ($all && !$this->canManage($user, $request)) {
                continue;
            }
            $out[] = ['request' => $request, 'files' => (int) $row['file_count'], 'space' => (string) $row['space_name']];
        }

        return $out;
    }

    public function close(User $user, UploadRequest $request, Actor $actor): void
    {
        $this->assertManage($user, $request);
        $this->end($request, 'closed');
        $this->audit->record($actor, 'upload_request.close', 'upload_request', $request->uuid);
    }

    public function extend(User $user, UploadRequest $request, int $days, Actor $actor): void
    {
        $this->assertManage($user, $request);
        if ($request->endedReason === 'closed') {
            throw new UserError('request.error.reopen');
        }
        if (!in_array($request->mode, $this->modes(), true)) {
            // Made before the setting was turned on: it runs out, but does not get more time.
            throw new UserError('request.error.identified_only');
        }
        $rules = $this->links->rules($request->isSensitive());
        $maxEnd = strtotime($request->createdAt . ' UTC') + $rules['maxDays'] * 86400;
        $newEnd = min(time() + max(1, $days) * 86400, $maxEnd);
        if ($newEnd <= time()) {
            throw new UserError('share.error.days', ['max' => $rules['maxDays']]);
        }
        $folderId = $request->folderId;
        $folder = $folderId === null ? null : $this->items->find($folderId);
        if ($folder === null || $folder->isDeleted()) {
            // The folder was removed, for example by the inbox clean-up: files need a new one.
            // It belongs to the requester, so "own files only" people see it.
            $requester = $this->users->find($request->createdBy);
            $space = $this->spaces->find($request->spaceId) ?? throw new UserError('files.error.not_found');
            $owner = $requester !== null && $requester->isActive() ? $requester : $user;
            $folderId = $this->createRequestFolder($owner, $space, $request->title, $actor)->id;
        }
        $this->db->execute(
            'UPDATE upload_requests SET folder_id = ?, expires_at = FROM_UNIXTIME(?), ended_at = NULL, ended_reason = NULL,
                updated_at = UTC_TIMESTAMP()
             WHERE id = ?',
            [$folderId, $newEnd, $request->id],
        );
        $this->audit->record($actor, 'upload_request.extend', 'upload_request', $request->uuid, ['expires_at' => gmdate('Y-m-d H:i:s', $newEnd)]);
    }

    /** Ends expired requests and erases their token copies. Run by cron. */
    public function expireDue(): int
    {
        $ended = $this->db->execute(
            "UPDATE upload_requests SET ended_at = UTC_TIMESTAMP(), ended_reason = 'expired', public_token_enc = NULL, updated_at = UTC_TIMESTAMP()
             WHERE ended_at IS NULL AND expires_at <= UTC_TIMESTAMP()",
        );
        $this->db->execute(
            'UPDATE upload_request_recipients r JOIN upload_requests q ON q.id = r.request_id SET r.token_enc = NULL
             WHERE q.ended_at IS NOT NULL AND r.token_enc IS NOT NULL',
        );

        return $ended;
    }

    /** Limits a new file must fit: file count, sizes, extensions, quota. */
    public function assertAccepts(UploadRequest $request, string $name, int $size): void
    {
        if (!$request->isLive()) {
            throw new UserError('request.error.closed');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($request->extensions !== null && !in_array($ext, $request->extensions, true)) {
            throw new UserError('request.error.extension', ['allowed' => implode(', ', $request->extensions)]);
        }
        if ($request->maxFileBytes !== null && $size > $request->maxFileBytes) {
            throw new UserError('upload.error.too_large', ['max' => UploadService::formatBytes($request->maxFileBytes)]);
        }
        $stats = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes FROM items WHERE received_via_request_id = ? AND deleted_at IS NULL',
            [$request->id],
        );
        if ($request->maxFiles !== null && (int) ($stats['n'] ?? 0) >= $request->maxFiles) {
            throw new UserError('request.error.max_files', ['max' => $request->maxFiles]);
        }
        if ($request->maxBytesTotal !== null && (int) ($stats['bytes'] ?? 0) + $size > $request->maxBytesTotal) {
            throw new UserError('request.error.max_total', ['max' => UploadService::formatBytes($request->maxBytesTotal)]);
        }
        $space = $this->spaces->find($request->spaceId) ?? throw new UserError('files.error.not_found');
        $this->files->assertQuota($space, $size);
        $max = (int) $this->settings->get('uploads.max_file_bytes', 10 * 1024 ** 3);
        if ($size < 0 || $size > $max) {
            throw new UserError('upload.error.too_large', ['max' => UploadService::formatBytes($max)]);
        }
    }

    /**
     * Account recipients for guest mode.
     *
     * @return list<array{email: string, name: ?string, user_id: ?int}>
     */
    private function accounts(string $emails): array
    {
        $out = [];
        foreach (LinkService::splitEmails($emails) as $email) {
            $user = $this->users->findByEmail($email);
            if ($user === null || $user->status === 'disabled') {
                throw new UserError('share.error.no_account', ['email' => $email]);
            }
            $out[] = ['email' => $user->email, 'name' => $user->displayName, 'user_id' => $user->id];
        }

        return $out;
    }

    /** @param array{email: string, name: ?string, user_id: ?int, token: string} $recipient */
    private function invite(UploadRequest $request, User $creator, array $recipient): void
    {
        $zone = $recipient['user_id'] === null ? null : $this->users->find($recipient['user_id'])?->timezone;
        $this->mailer->queue($recipient['email'], $recipient['name'], 'upload_request', [
            'sender' => $creator->name(),
            'title' => $request->title,
            'shareMessage' => (string) $request->message,
            'expires' => LinkService::formatTime($request->expiresAt, $zone),
            'link' => $this->url->absolute('/r/' . $recipient['token']),
            'signIn' => $request->mode === 'guest',
        ]);
    }

    /** @param list<Item> $items */
    private function notifyRequester(UploadRequest $request, array $items): void
    {
        $ids = array_map(static fn (Item $i): int => $i->id, $items);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->db->execute("UPDATE items SET received_notified_at = UTC_TIMESTAMP() WHERE id IN ({$marks})", $ids);

        $requester = $this->users->find($request->createdBy);
        $space = $this->spaces->find($request->spaceId);
        $folder = $request->folderId === null ? null : $this->items->find($request->folderId);
        if ($requester === null || !$requester->isActive() || $space === null || $folder === null) {
            return;
        }
        $this->mailer->queue($requester->email, $requester->displayName, 'files_received', [
            'title' => $request->title,
            'count' => count($items),
            'files' => $request->isSensitive() ? [] : array_map(static fn (Item $i): string => $i->name, $items),
            'link' => $this->url->absolute('/app/spaces/' . $space->slug . '/' . rawurlencode($folder->name)),
        ]);
    }

    /** A folder of its own for a request, e.g. "2026-12-11 Tax documents". */
    private function createRequestFolder(User $user, Space $space, string $title, Actor $actor): Item
    {
        for ($n = 1; true; $n++) {
            try {
                return $this->files->createFolder($user, $space, null, gmdate('Y-m-d') . ' ' . $title . ($n > 1 ? " ({$n})" : ''), $actor);
            } catch (UserError $e) {
                if ($e->key !== 'files.error.name_taken' || $n >= 50) {
                    throw $e;
                }
            }
        }
    }

    private function end(UploadRequest $request, string $reason): void
    {
        $this->db->execute(
            'UPDATE upload_requests SET ended_at = UTC_TIMESTAMP(), ended_reason = ?, public_token_enc = NULL, updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND ended_at IS NULL',
            [$reason, $request->id],
        );
        $this->db->execute('UPDATE upload_request_recipients SET token_enc = NULL WHERE request_id = ?', [$request->id]);
    }

    private function assertManage(User $user, UploadRequest $request): void
    {
        if (!$this->canManage($user, $request)) {
            throw new UserError('files.error.forbidden');
        }
    }

    private static function optional(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]) === false) {
            throw new UserError('share.error.limit_value');
        }

        return (int) $value;
    }

    /** @return list<string>|null "pdf, .DOCX; jpg" -> ["pdf", "docx", "jpg"] */
    public static function extensions(string $text): ?array
    {
        $list = [];
        foreach (preg_split('/[\s,;]+/', strtolower($text)) ?: [] as $ext) {
            $ext = ltrim(trim($ext), '.');
            if ($ext === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9]{1,10}$/', $ext) !== 1) {
                throw new UserError('request.error.extension_format');
            }
            $list[$ext] = true;
        }

        return $list === [] ? null : array_keys($list);
    }
}

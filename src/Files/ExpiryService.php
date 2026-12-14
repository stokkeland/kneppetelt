<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\UserError;
use Kneppetelt\Core\Url;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * File expiry. Every new file gets an expiry date from its space (or the site
 * default, 60 days; 0 = never). Cron warns the people concerned a few days
 * before, moves expired files to the trash, and the trash purge removes them
 * for good later. Share links to an expired file end, as for any deleted file.
 */
final class ExpiryService
{
    /** The furthest a file's expiry can be set. */
    public const MAX_DAYS = 3650;

    public function __construct(
        private readonly Database $db,
        private readonly ItemRepository $items,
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
     * Sets when a file expires: a date (Y-m-d, the file goes at the end of that
     * day, UTC) or null for never. Needs the right to change the file. Taking
     * "never" away from someone else's file needs a manager, as it can make
     * the file disappear.
     */
    public function setExpiry(User $user, Item $item, ?string $date, Actor $actor): void
    {
        $space = $this->files->spaceOf($item);
        $policy = $this->files->policy();
        if ($item->isFolder || $item->isDeleted() || !$policy->can($user, Policy::MODIFY, $space, $item)) {
            throw new UserError('files.error.forbidden');
        }
        $own = $item->uploadedBy === $user->id || $item->receivedFor === $user->id;
        if ($date !== null && $item->expiresAt === null && !$own && !$policy->can($user, Policy::LOWER, $space, $item)) {
            throw new UserError('files.error.expiry_needs_manager');
        }

        $expires = null;
        if ($date !== null) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if ($day === false || $day->format('Y-m-d') !== $date) {
                throw new UserError('files.error.expiry_date');
            }
            $end = $day->setTime(23, 59, 59);
            if ($end->getTimestamp() <= time() || $end->getTimestamp() > time() + self::MAX_DAYS * 86400) {
                throw new UserError('files.error.expiry_date');
            }
            $expires = $end->format('Y-m-d H:i:s');
        }
        if ($expires === $item->expiresAt) {
            return;
        }

        $this->items->update($item->id, ['expires_at' => $expires, 'expiry_warned_at' => null]);
        $this->audit->record($actor, 'item.expiry', 'item', $item->uuid, [
            'space' => $space->slug, 'path' => $this->files->pathOf($item), 'from' => $item->expiresAt, 'to' => $expires ?? 'never',
        ]);
    }

    /** Moves files past their expiry to the trash. Run by cron. Returns how many. */
    public function expireDue(): int
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM items WHERE deleted_at IS NULL AND is_folder = 0 AND expires_at IS NOT NULL
                AND expires_at <= UTC_TIMESTAMP() ORDER BY expires_at LIMIT 2000',
        );
        $count = 0;
        foreach ($rows as $row) {
            $item = Item::fromRow($row);
            try {
                $this->files->trashExpired($item, Actor::cron());
                $count++;
            } catch (\Throwable) {
                // A storage hiccup: try again on the next run.
                continue;
            }
        }

        return $count;
    }

    /**
     * Emails a warning about files that expire within `items.expiry_warning_days`:
     * to the uploader, or for files without one (picked up over SFTP, or from a
     * disabled user) to the space's managers. One email per person, once per
     * file. Sensitive files are counted, never named. Run by cron daily.
     */
    public function warnExpiring(): int
    {
        $days = max(1, (int) $this->settings->get('items.expiry_warning_days', 7));
        $rows = $this->db->fetchAll(
            'SELECT * FROM items WHERE deleted_at IS NULL AND is_folder = 0 AND expires_at IS NOT NULL
                AND expiry_warned_at IS NULL AND expires_at <= UTC_TIMESTAMP() + INTERVAL ? DAY ORDER BY expires_at LIMIT 5000',
            [$days],
        );
        /** @var array<string, array{name: ?string, files: list<array{name: string, space: string, expires: string, url: string}>, hidden: int}> $byRecipient */
        $byRecipient = [];
        $spaces = [];
        foreach ($rows as $row) {
            $item = Item::fromRow($row);
            $space = $spaces[$item->spaceId] ??= $this->spaces->find($item->spaceId);
            if ($space === null) {
                continue;
            }
            $owner = $item->uploadedBy === null ? null : $this->users->find($item->uploadedBy);
            $recipients = $owner !== null && $owner->isActive()
                ? [['email' => $owner->email, 'name' => $owner->displayName]]
                : $this->spaces->managers($space);
            $sensitive = $this->files->isSensitive($item, $space);
            foreach ($recipients as $recipient) {
                $email = $recipient['email'];
                $byRecipient[$email] ??= ['name' => $recipient['name'], 'files' => [], 'hidden' => 0];
                if ($sensitive) {
                    $byRecipient[$email]['hidden']++;
                } else {
                    $byRecipient[$email]['files'][] = [
                        'name' => $this->files->pathOf($item),
                        'space' => $space->name,
                        'expires' => substr((string) $item->expiresAt, 0, 10),
                        'url' => $this->url->absolute('/app/spaces/' . $space->slug, ['sort' => 'expires']),
                    ];
                }
            }
            $this->items->update($item->id, ['expiry_warned_at' => gmdate('Y-m-d H:i:s')]);
        }

        foreach ($byRecipient as $email => $entry) {
            $this->mailer->queue($email, $entry['name'], 'files_expiring', [
                'files' => $entry['files'],
                'hidden' => $entry['hidden'],
                'days' => $days,
                'count' => count($entry['files']) + $entry['hidden'],
            ]);
        }

        return count($byRecipient);
    }
}

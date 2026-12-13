<?php

declare(strict_types=1);

namespace Kneppetelt\Scanning;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Logger;
use Kneppetelt\Core\Settings;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Modules\ModuleRegistry;
use Kneppetelt\Storage\StorageService;

/**
 * Virus scanning of every uploaded file. See docs/plan/05-sharing-and-receiving.md ("Upload safety").
 *
 * - Small uploads are scanned before they are stored, so an infected file never
 *   reaches the storage.
 * - Larger ones (or any while clamd is down) are stored as "pending": they cannot
 *   be downloaded until cron has scanned them.
 * - Infected files found later are moved to a quarantine folder at the storage
 *   root (outside every space) and hidden; admins are emailed.
 * - Files bigger than clamd can scan (4 GB) are "skipped" in standard spaces and
 *   refused in sensitive ones (decision 26).
 */
final class ScanService
{
    public const QUARANTINE = '.kneppetelt-quarantine';

    private ?ClamavScanner $scanner = null;

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly Settings $settings,
        private readonly Database $db,
        private readonly ItemRepository $items,
        private readonly SpaceRepository $spaces,
        private readonly StorageService $storages,
        private readonly AuditLog $audit,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
        private readonly string $tmpDir,
    ) {
    }

    public function enabled(): bool
    {
        return $this->modules->isEnabled('scan.clamav');
    }

    /** Largest file clamd will scan. */
    public function maxBytes(): int
    {
        return (int) $this->settings->get('scan.max_bytes', 4000 * 1024 * 1024);
    }

    /** Uploads up to this size are scanned before the upload finishes. */
    public function syncMaxBytes(): int
    {
        return (int) $this->settings->get('scan.sync_max_bytes', 100 * 1024 * 1024);
    }

    public function scanner(): ClamavScanner
    {
        return $this->scanner ??= new ClamavScanner(
            (string) $this->settings->get('scan.socket', 'unix:///var/run/clamav/clamd.ctl'),
            (int) $this->settings->get('scan.timeout_seconds', 300),
        );
    }

    /** Replaces the scanner (used by tests). */
    public function useScanner(ClamavScanner $scanner): void
    {
        $this->scanner = $scanner;
    }

    /**
     * Decides the scan status of a new upload, scanning it now if it is small.
     *
     * @return array{status: string, detail: ?string} status: clean, infected, skipped or pending
     */
    public function scanUpload(string $path, int $size): array
    {
        if (!$this->enabled()) {
            return ['status' => 'skipped', 'detail' => 'scanning disabled'];
        }
        if ($size > $this->maxBytes()) {
            return ['status' => 'skipped', 'detail' => 'too large to scan'];
        }
        if ($size > $this->syncMaxBytes()) {
            return ['status' => 'pending', 'detail' => null];
        }

        try {
            $result = $this->scanner()->scanFile($path);

            return $result['infected']
                ? ['status' => 'infected', 'detail' => $result['detail']]
                : ['status' => 'clean', 'detail' => null];
        } catch (ScanException $e) {
            $this->logger->warning('Upload scan failed, file left pending', ['error' => $e->getMessage()]);

            return ['status' => 'pending', 'detail' => null];
        }
    }

    /**
     * Scans files waiting for a scan. Run by cron every minute.
     *
     * @return array{clean: int, infected: int, skipped: int, failed: int}
     */
    public function scanPending(int $limit = 20): array
    {
        $stats = ['clean' => 0, 'infected' => 0, 'skipped' => 0, 'failed' => 0];
        if (!$this->enabled()) {
            return $stats;
        }

        foreach ($this->items->pendingScan($limit) as $item) {
            if ($item->size > $this->maxBytes()) {
                $this->setStatus($item, 'skipped', 'too large to scan');
                $stats['skipped']++;
                continue;
            }

            $space = $this->spaces->find($item->spaceId);
            $tmp = tempnam($this->tmpDir, 'scan');
            if ($space === null || $tmp === false) {
                $stats['failed']++;
                continue;
            }
            try {
                $out = fopen($tmp, 'wb');
                if ($out === false) {
                    throw new ScanException('Cannot write a temporary file.');
                }
                try {
                    $this->storages->driver($space->storageId)->readTo($item->storageKey, $out);
                } finally {
                    fclose($out);
                }

                $result = $this->scanner()->scanFile($tmp);
                if ($result['infected']) {
                    $this->quarantine($item, $result['detail']);
                    $stats['infected']++;
                } else {
                    $this->setStatus($item, 'clean', null);
                    $stats['clean']++;
                }
            } catch (\Throwable $e) {
                // clamd down or storage unreachable: leave it pending for the next run.
                $this->logger->warning('Scan of pending file failed', ['item' => $item->uuid, 'error' => $e->getMessage()]);
                $stats['failed']++;
                if ($e instanceof ScanException) {
                    break;
                }
            } finally {
                @unlink($tmp);
            }
        }

        return $stats;
    }

    /** Records and reports an infected upload that was refused before being stored. */
    public function reportRejectedUpload(Actor $actor, string $spaceUuid, string $name, string $detail): void
    {
        $this->audit->record($actor, 'item.upload_rejected_infected', 'space', $spaceUuid, ['name' => $name, 'signature' => $detail]);
        $this->alertAdmins($name, $detail, $actor->label ?? 'unknown');
    }

    private function quarantine(Item $item, string $detail): void
    {
        $space = $this->spaces->find($item->spaceId);
        if ($space !== null) {
            try {
                $this->storages->driver($space->storageId)->move(
                    $item->storageKey,
                    self::QUARANTINE . '/' . $item->uuid . '-' . $item->name,
                );
            } catch (\Throwable $e) {
                $this->logger->error('Could not move infected file to quarantine', ['item' => $item->uuid, 'error' => $e->getMessage()]);
            }
        }

        $this->items->update($item->id, [
            'scan_status' => 'infected',
            'scan_detail' => mb_substr($detail, 0, 255),
            'scanned_at' => gmdate('Y-m-d H:i:s'),
            'deleted_at' => gmdate('Y-m-d H:i:s'),
            'storage_key' => self::QUARANTINE . '/' . $item->uuid . '-' . $item->name,
        ]);
        $this->audit->record(Actor::cron(), 'item.infected', 'item', $item->uuid, ['name' => $item->name, 'signature' => $detail]);

        $uploader = $item->uploadedBy === null ? null : $this->db->fetchValue('SELECT email FROM users WHERE id = ?', [$item->uploadedBy]);
        $this->alertAdmins($item->name, $detail, is_string($uploader) ? $uploader : 'unknown');
    }

    private function setStatus(Item $item, string $status, ?string $detail): void
    {
        $this->items->update($item->id, ['scan_status' => $status, 'scan_detail' => $detail, 'scanned_at' => gmdate('Y-m-d H:i:s')]);
    }

    private function alertAdmins(string $name, string $detail, string $uploader): void
    {
        foreach ($this->db->fetchAll("SELECT email, display_name FROM users WHERE user_type = 'admin' AND status = 'active'") as $admin) {
            $name = $admin['display_name'] === null ? null : (string) $admin['display_name'];
            $this->mailer->queue((string) $admin['email'], $name, 'malware_found', [
                'fileName' => $name,
                'signature' => $detail,
                'uploader' => $uploader,
            ]);
        }
    }
}

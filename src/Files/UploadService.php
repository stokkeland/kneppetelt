<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\UserError;
use Kneppetelt\Scanning\ScanService;
use Kneppetelt\Storage\StorageKey;
use Kneppetelt\Users\User;

/**
 * Chunked, resumable uploads of up to 10 GB.
 *
 *  1. start()      checks permission, quota and size; returns an upload id and chunk size
 *  2. append()     adds one chunk at the next offset (the client resumes from `received`)
 *  3. complete()   hashes, detects the type, scans (small files), stores, records
 *
 * Chunks are 8 MB by default, so PHP's upload_max_filesize/post_max_size stay small.
 * Partial uploads are removed by cron after 24 hours without progress.
 */
final class UploadService
{
    public function __construct(
        private readonly Database $db,
        private readonly ItemRepository $items,
        private readonly SpaceRepository $spaces,
        private readonly FileService $files,
        private readonly ScanService $scanner,
        private readonly Settings $settings,
        private readonly string $tmpDir,
    ) {
    }

    /** @return array{upload: string, chunkBytes: int, received: int} */
    public function start(User $user, Space $space, ?Item $parent, string $name, int $size): array
    {
        $this->files->assertFolderTarget($user, $space, $parent);
        if (StorageKey::cleanName($name) === null) {
            throw new UserError('files.error.name_invalid');
        }
        $max = (int) $this->settings->get('uploads.max_file_bytes', 10 * 1024 ** 3);
        if ($size < 0 || $size > $max) {
            throw new UserError('upload.error.too_large', ['max' => self::formatBytes($max)]);
        }
        $this->files->assertQuota($space, $size);
        // Decision 26: files clamd cannot scan are refused in sensitive places.
        if ($this->scanner->enabled() && $size > $this->scanner->maxBytes() && $this->files->isSensitiveTarget($space, $parent)) {
            throw new UserError('upload.error.too_large_to_scan', ['max' => self::formatBytes($this->scanner->maxBytes())]);
        }

        $chunk = max(1024 * 1024, (int) $this->settings->get('uploads.chunk_bytes', 8 * 1024 * 1024));
        $uuid = Crypto::uuid();
        $this->ensureTmpDir();
        if (@file_put_contents($this->partPath($uuid), '') === false) {
            throw new \RuntimeException('Cannot create the upload file in var/tmp/uploads.');
        }
        $this->db->execute(
            'INSERT INTO upload_sessions (uuid, user_id, space_id, parent_id, name, total_bytes, chunk_bytes, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 24 HOUR, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$uuid, $user->id, $space->id, $parent?->id, $name, $size, $chunk],
        );

        return ['upload' => $uuid, 'chunkBytes' => $chunk, 'received' => 0];
    }

    /**
     * Starts an upload through an upload request. The caller has checked the
     * request (who may upload, limits); the file lands in the request's folder.
     *
     * @return array{upload: string, chunkBytes: int, received: int}
     */
    public function startForRequest(
        UploadOwner $owner,
        int $requestId,
        ?int $recipientId,
        int $spaceId,
        int $folderId,
        string $name,
        int $size,
    ): array {
        if (StorageKey::cleanName($name) === null) {
            throw new UserError('files.error.name_invalid');
        }
        $chunk = max(1024 * 1024, (int) $this->settings->get('uploads.chunk_bytes', 8 * 1024 * 1024));
        $uuid = Crypto::uuid();
        $this->ensureTmpDir();
        if (@file_put_contents($this->partPath($uuid), '') === false) {
            throw new \RuntimeException('Cannot create the upload file in var/tmp/uploads.');
        }
        $this->db->execute(
            'INSERT INTO upload_sessions (uuid, user_id, request_id, recipient_id, owner_hash, space_id, parent_id, name, total_bytes,
                chunk_bytes, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 24 HOUR, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$uuid, $owner->userId, $requestId, $recipientId, $owner->sessionHash, $spaceId, $folderId, $name, $size, $chunk],
        );

        return ['upload' => $uuid, 'chunkBytes' => $chunk, 'received' => 0];
    }

    /**
     * Finishes an upload made through a request: hash, type, scan, then $store
     * (which records the file) is called with the temporary file.
     *
     * @param callable(string, int, string, string, array{status: string, detail: ?string}, array<string, mixed>): Item $store
     *        (path, size, sha256, mime, scan, upload session row)
     * @param callable(string): void $onInfected receives the signature name
     */
    public function completeWith(UploadOwner $owner, string $uuid, callable $store, callable $onInfected): Item
    {
        $session = $this->session($owner, $uuid);
        $path = $this->partPath($uuid);
        $total = (int) $session['total_bytes'];
        clearstatcache(true, $path);
        if ((int) $session['received_bytes'] !== $total || !is_file($path) || filesize($path) !== $total) {
            throw new UserError('upload.error.incomplete');
        }

        $sha256 = (string) hash_file('sha256', $path);
        $mime = self::detectMime($path);
        $scan = $this->scanner->scanUpload($path, $total);
        if ($scan['status'] === 'infected') {
            @unlink($path);
            $this->finish((int) $session['id'], 'abandoned');
            $onInfected((string) $scan['detail']);
            throw new UserError('upload.error.infected');
        }

        try {
            $item = $store($path, $total, $sha256, $mime, $scan, $session);
        } finally {
            @unlink($path);
        }
        $this->finish((int) $session['id'], 'complete');

        return $item;
    }

    /** @return array{received: int, total: int} */
    public function status(User|UploadOwner $user, string $uuid): array
    {
        $session = $this->session($user, $uuid);

        return ['received' => (int) $session['received_bytes'], 'total' => (int) $session['total_bytes']];
    }

    /**
     * Appends one chunk read from $body. $offset must equal the bytes received so
     * far: a retried chunk after a lost response is answered with the current count.
     *
     * @param resource $body
     */
    public function append(User|UploadOwner $user, string $uuid, int $offset, $body): int
    {
        $session = $this->session($user, $uuid);
        $received = (int) $session['received_bytes'];
        $total = (int) $session['total_bytes'];
        $chunk = (int) $session['chunk_bytes'];

        if ($offset !== $received) {
            throw new UserError('upload.error.offset', ['received' => $received]);
        }

        $out = @fopen($this->partPath($uuid), 'r+b');
        if ($out === false || fseek($out, $offset) !== 0) {
            throw new UserError('upload.error.expired');
        }
        try {
            $written = stream_copy_to_stream($body, $out, $chunk + 1);
        } finally {
            fclose($out);
        }
        if ($written === false || $written > $chunk || $received + $written > $total) {
            // Undo the oversized write, so the client can retry cleanly.
            $truncate = fopen($this->partPath($uuid), 'r+b');
            if ($truncate !== false) {
                ftruncate($truncate, max(0, $received));
                fclose($truncate);
            }
            throw new UserError('upload.error.chunk_size');
        }

        $this->db->execute(
            'UPDATE upload_sessions SET received_bytes = received_bytes + ?, expires_at = UTC_TIMESTAMP() + INTERVAL 24 HOUR,
                updated_at = UTC_TIMESTAMP() WHERE id = ? AND received_bytes = ?',
            [$written, $session['id'], $received],
        );

        return $received + $written;
    }

    /** Finishes an upload: scan, store, record. Returns the new item. */
    public function complete(User $user, string $uuid, Actor $actor): Item
    {
        $session = $this->session($user, $uuid);
        $path = $this->partPath($uuid);
        $total = (int) $session['total_bytes'];
        clearstatcache(true, $path);
        if ((int) $session['received_bytes'] !== $total || !is_file($path) || filesize($path) !== $total) {
            throw new UserError('upload.error.incomplete');
        }

        $space = $this->spaces->find((int) $session['space_id']) ?? throw new UserError('files.error.not_found');
        $parent = $session['parent_id'] === null ? null : $this->items->find((int) $session['parent_id']);
        if ($session['parent_id'] !== null && $parent === null) {
            throw new UserError('files.error.not_found');
        }

        $sha256 = (string) hash_file('sha256', $path);
        $mime = self::detectMime($path);
        $scan = $this->scanner->scanUpload($path, $total);

        if ($scan['status'] === 'infected') {
            @unlink($path);
            $this->finish((int) $session['id'], 'abandoned');
            $this->scanner->reportRejectedUpload($actor, $space->uuid, (string) $session['name'], (string) $scan['detail']);
            throw new UserError('upload.error.infected');
        }

        try {
            $item = $this->files->storeUpload($user, $space, $parent, (string) $session['name'], $path, $total, $sha256, $mime, $scan, $actor);
        } finally {
            @unlink($path);
        }
        $this->finish((int) $session['id'], 'complete');

        return $item;
    }

    public function abort(User|UploadOwner $user, string $uuid): void
    {
        $session = $this->session($user, $uuid);
        @unlink($this->partPath($uuid));
        $this->finish((int) $session['id'], 'abandoned');
    }

    /** Removes uploads with no progress for 24 hours. Run by cron. */
    public function cleanup(): int
    {
        $removed = 0;
        foreach ($this->db->fetchAll("SELECT id, uuid FROM upload_sessions WHERE status = 'receiving' AND expires_at < UTC_TIMESTAMP()") as $row) {
            @unlink($this->partPath((string) $row['uuid']));
            $this->finish((int) $row['id'], 'abandoned');
            $removed++;
        }
        $this->db->execute("DELETE FROM upload_sessions WHERE status <> 'receiving' AND updated_at < UTC_TIMESTAMP() - INTERVAL 7 DAY");

        return $removed;
    }

    /** MIME type from the file's content (never from the client). */
    public static function detectMime(string $path): string
    {
        if (!function_exists('finfo_open')) {
            return 'application/octet-stream';
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $type = $finfo === false ? false : finfo_file($finfo, $path);

        return is_string($type) && preg_match('#^[\w.+-]+/[\w.+-]+$#', $type) === 1 ? $type : 'application/octet-stream';
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : number_format($value, $value < 10 ? 1 : 0)) . ' ' . $units[$unit];
    }

    /** @return array<string, mixed> */
    private function session(User|UploadOwner $owner, string $uuid): array
    {
        $owner = $owner instanceof User ? UploadOwner::user($owner) : $owner;
        $session = $owner->userId !== null
            ? $this->db->fetchOne(
                "SELECT * FROM upload_sessions WHERE uuid = ? AND user_id = ? AND status = 'receiving' AND expires_at > UTC_TIMESTAMP()",
                [$uuid, $owner->userId],
            )
            : $this->db->fetchOne(
                "SELECT * FROM upload_sessions WHERE uuid = ? AND user_id IS NULL AND owner_hash = ? AND status = 'receiving'
                 AND expires_at > UTC_TIMESTAMP()",
                [$uuid, (string) $owner->sessionHash],
            );

        return $session ?? throw new UserError('upload.error.expired');
    }

    private function finish(int $id, string $status): void
    {
        $this->db->execute('UPDATE upload_sessions SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$status, $id]);
    }

    private function partPath(string $uuid): string
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1) {
            throw new UserError('upload.error.expired');
        }

        return $this->tmpDir . '/' . $uuid . '.part';
    }

    private function ensureTmpDir(): void
    {
        if (!is_dir($this->tmpDir) && !@mkdir($this->tmpDir, 0o750, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException('Cannot create var/tmp/uploads.');
        }
    }
}

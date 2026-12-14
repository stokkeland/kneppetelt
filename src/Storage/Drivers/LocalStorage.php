<?php

declare(strict_types=1);

namespace Kneppetelt\Storage\Drivers;

use Kneppetelt\Storage\StorageDriver;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageKey;

/**
 * Files in a folder on this server, e.g. /srv/kneppetelt/storage.
 *
 * The root must be outside the web root (checked when the storage is saved)
 * and writable by the PHP-FPM user. Files keep readable names, so the folder
 * can be backed up and browsed with normal tools.
 */
final class LocalStorage implements StorageDriver
{
    private readonly string $root;

    public function __construct(string $root)
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root === '') {
            throw new StorageException('Local storage root is not set.');
        }
        $this->root = $root;
    }

    public function root(): string
    {
        return $this->root;
    }

    public function check(): void
    {
        if (!is_dir($this->root)) {
            throw new StorageException("Folder {$this->root} does not exist.");
        }
        $probe = $this->root . '/.kneppetelt-write-test-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') === false) {
            throw new StorageException("Folder {$this->root} is not writable by the web server user.");
        }
        @unlink($probe);
    }

    public function putFile(string $key, string $sourcePath): void
    {
        $target = $this->path($key);
        $this->ensureDir(dirname($target));
        $partial = $target . '.kneppetelt-partial';

        // Write next to the target first, then rename: readers never see half a file.
        if (!@rename($sourcePath, $partial) && !@copy($sourcePath, $partial)) {
            throw new StorageException("Cannot write {$key}.");
        }
        if (!@rename($partial, $target)) {
            @unlink($partial);
            throw new StorageException("Cannot write {$key}.");
        }
    }

    public function readTo(string $key, $out, int $offset = 0, ?int $length = null): void
    {
        $in = @fopen($this->path($key), 'rb');
        if ($in === false) {
            throw new StorageException("Cannot read {$key}.");
        }
        try {
            if ($offset > 0 && fseek($in, $offset) !== 0) {
                throw new StorageException("Cannot seek in {$key}.");
            }
            if (stream_copy_to_stream($in, $out, $length ?? -1) === false) {
                throw new StorageException("Reading {$key} failed.");
            }
        } finally {
            fclose($in);
        }
    }

    public function stat(string $key): ?array
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (is_dir($path)) {
            return ['size' => 0, 'isFolder' => true];
        }
        if (is_file($path)) {
            return ['size' => (int) filesize($path), 'isFolder' => false];
        }

        return null;
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path) && !@unlink($path)) {
            throw new StorageException("Cannot delete {$key}.");
        }
    }

    public function deleteFolder(string $key): void
    {
        $path = $this->path($key);
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $ok = $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            if (!$ok) {
                throw new StorageException("Cannot delete inside {$key}.");
            }
        }
        if (!@rmdir($path)) {
            throw new StorageException("Cannot delete folder {$key}.");
        }
    }

    public function createFolder(string $key): void
    {
        $this->ensureDir($this->path($key));
    }

    public function move(string $from, string $to): void
    {
        $source = $this->path($from);
        $target = $this->path($to);
        if (!file_exists($source)) {
            throw new StorageException("Nothing to move at {$from}.");
        }
        // A change of letter case only is fine on case-insensitive filesystems.
        if (file_exists($target) && strcasecmp($source, $target) !== 0) {
            throw new StorageException("{$to} already exists.");
        }
        $this->ensureDir(dirname($target));
        if (!@rename($source, $target)) {
            throw new StorageException("Cannot move {$from} to {$to}.");
        }
    }

    public function copy(string $from, string $to): void
    {
        $target = $this->path($to);
        $this->ensureDir(dirname($target));
        $partial = $target . '.kneppetelt-partial';
        if (!@copy($this->path($from), $partial) || !@rename($partial, $target)) {
            @unlink($partial);
            throw new StorageException("Cannot copy {$from} to {$to}.");
        }
    }

    public function listTree(string $prefix): iterable
    {
        $base = $this->path($prefix);
        if (!is_dir($base)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $name = $item->getFilename();
            if (str_starts_with($name, '.kneppetelt') || str_ends_with($name, '.kneppetelt-partial') || $item->isLink()) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($this->root) + 1);
            yield [
                'key' => $relative,
                'size' => $item->isDir() ? 0 : (int) $item->getSize(),
                'isFolder' => $item->isDir(),
                'modified' => (int) $item->getMTime(),
            ];
        }
    }

    private function path(string $key): string
    {
        return $this->root . '/' . StorageKey::assertSafe($key);
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new StorageException('Cannot create folder ' . substr($dir, strlen($this->root) + 1) . '.');
        }
    }
}

<?php

declare(strict_types=1);

namespace Kneppetelt\Storage;

/**
 * Rules for storage keys and file names. A key must never be able to point
 * outside its storage root (path traversal).
 */
final class StorageKey
{
    /** Longest file or folder name, in bytes (the limit of most filesystems). */
    public const MAX_NAME_BYTES = 255;

    /** Joins key segments with "/". Each segment must already be a safe name or key. */
    public static function join(string ...$parts): string
    {
        $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));

        return self::assertSafe(implode('/', $parts));
    }

    /** Throws unless $key is a relative path with no empty, "." or ".." segments. */
    public static function assertSafe(string $key): string
    {
        if (
            $key === ''
            || str_starts_with($key, '/')
            || str_ends_with($key, '/')
            || str_contains($key, '\\')
            || str_contains($key, "\0")
            || preg_match('#(^|/)\.{1,2}(/|$)#', $key) === 1
            || str_contains($key, '//')
            || preg_match('/[\x00-\x1F\x7F]/', $key) === 1
        ) {
            throw new StorageException('Unsafe storage key.');
        }

        return $key;
    }

    /** The parent part of a key, or '' for a top-level key. */
    public static function parent(string $key): string
    {
        $pos = strrpos($key, '/');

        return $pos === false ? '' : substr($key, 0, $pos);
    }

    /**
     * Cleans a file or folder name from a user. Returns null if nothing usable
     * is left. Normalizes Unicode (NFC), replaces characters Windows and
     * storage services reject, and trims spaces and dots at the ends.
     */
    public static function cleanName(string $name): ?string
    {
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        }
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = preg_replace('#[/\\\\:*?"<>|]#u', '_', $name) ?? '';
        $name = trim($name, " .\t");

        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }
        // Device names that Windows cannot store (CON, NUL, COM1...).
        if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\..*)?$/i', $name) === 1) {
            $name = '_' . $name;
        }
        while (strlen($name) > self::MAX_NAME_BYTES) {
            // Shorten the base name, keeping the extension.
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            $keep = self::MAX_NAME_BYTES - ($ext === '' ? 0 : strlen($ext) + 1);
            $name = mb_strcut($base, 0, max(1, $keep)) . ($ext === '' ? '' : '.' . $ext);
            if ($keep < 1) {
                $name = mb_strcut($name, 0, self::MAX_NAME_BYTES);
            }
        }

        return $name;
    }

    /**
     * Cleans a space root folder name chosen by an admin: lower-case letters,
     * digits, "-", "_" and "/" for nesting.
     */
    public static function cleanRoot(string $root): ?string
    {
        $root = strtolower(trim(str_replace('\\', '/', $root), '/ '));
        if (preg_match('#^[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*$#', $root) !== 1 || strlen($root) > 200) {
            return null;
        }

        return $root;
    }

    /** True if one root equals, contains or is inside the other. */
    public static function overlaps(string $a, string $b): bool
    {
        return $a === $b || str_starts_with($a . '/', $b . '/') || str_starts_with($b . '/', $a . '/');
    }
}

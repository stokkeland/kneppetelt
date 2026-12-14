<?php

declare(strict_types=1);

namespace Kneppetelt\Storage;

/**
 * Where file bytes live. See docs/plan/05-sharing-and-receiving.md ("Storage drivers").
 *
 * Keys are relative paths with forward slashes, such as
 * "accounting/2026/report.pdf", checked by {@see StorageKey::assertSafe()}.
 * Every byte passes through the application: no driver ever hands a storage
 * path or URL to a browser.
 *
 * Methods throw {@see StorageException} when the backend fails.
 */
interface StorageDriver
{
    /** Checks the backend is reachable and writable. Throws with a readable reason if not. */
    public function check(): void;

    /** Stores the local file at $sourcePath under $key, replacing any file there. */
    public function putFile(string $key, string $sourcePath): void;

    /**
     * Writes the file's bytes, or the range starting at $offset, to $out.
     *
     * @param resource $out
     */
    public function readTo(string $key, $out, int $offset = 0, ?int $length = null): void;

    /** @return array{size: int, isFolder: bool}|null null when nothing exists at $key */
    public function stat(string $key): ?array;

    public function delete(string $key): void;

    /** Deletes a folder and everything in it. */
    public function deleteFolder(string $key): void;

    public function createFolder(string $key): void;

    /** Moves a file or a whole folder. */
    public function move(string $from, string $to): void;

    /** Copies one file. */
    public function copy(string $from, string $to): void;

    /**
     * Everything under $prefix, recursively. Keys are full keys (with the prefix).
     *
     * "modified" is the last change as a Unix time, when the storage knows it.
     *
     * @return iterable<array{key: string, size: int, isFolder: bool, modified?: int}>
     */
    public function listTree(string $prefix): iterable;
}

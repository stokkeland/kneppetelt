<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Fixed-window rate limiting in the database, so limits hold across PHP
 * processes. Bucket names are hashed before storage (they contain IPs and
 * email addresses).
 */
final class RateLimiter
{
    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
    ) {
    }

    /**
     * Counts one hit against $bucket and reports whether it is within $limit
     * hits per $windowSeconds.
     */
    public function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $key = $this->crypto->hash($bucket, 'rate-limit');
        $this->db->execute(
            'INSERT INTO rate_limits (bucket, hits, window_ends_at)
             VALUES (?, 1, UTC_TIMESTAMP() + INTERVAL ? SECOND)
             ON DUPLICATE KEY UPDATE
                hits = IF(window_ends_at <= UTC_TIMESTAMP(), 1, hits + 1),
                window_ends_at = IF(window_ends_at <= UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND, window_ends_at)',
            [$key, $windowSeconds, $windowSeconds],
        );

        return (int) $this->db->fetchValue('SELECT hits FROM rate_limits WHERE bucket = ?', [$key]) <= $limit;
    }

    /** True if $bucket is already over $limit, without counting a hit. */
    public function exceeded(string $bucket, int $limit): bool
    {
        $hits = $this->db->fetchValue(
            'SELECT hits FROM rate_limits WHERE bucket = ? AND window_ends_at > UTC_TIMESTAMP()',
            [$this->crypto->hash($bucket, 'rate-limit')],
        );

        return $hits !== null && (int) $hits > $limit;
    }

    public function clear(string $bucket): void
    {
        $this->db->execute('DELETE FROM rate_limits WHERE bucket = ?', [$this->crypto->hash($bucket, 'rate-limit')]);
    }

    /** Removes expired windows. Run by cron. */
    public function purge(): int
    {
        return $this->db->execute('DELETE FROM rate_limits WHERE window_ends_at <= UTC_TIMESTAMP()');
    }
}

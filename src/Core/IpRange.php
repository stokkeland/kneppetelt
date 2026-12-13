<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/** IPv4 and IPv6 addresses and CIDR ranges, for allow-lists. */
final class IpRange
{
    /**
     * Is $ip inside one of $ranges ("203.0.113.0/24", "2001:db8::/32" or a single address)?
     *
     * @param list<string> $ranges
     */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::contains($range, $ip)) {
                return true;
            }
        }

        return false;
    }

    public static function contains(string $range, string $ip): bool
    {
        $parts = explode('/', $range, 2);
        $network = $parts[0];
        $bits = $parts[1] ?? null;
        $net = @inet_pton(trim($network));
        $addr = @inet_pton(trim($ip));
        if ($net === false || $addr === false || strlen($net) !== strlen($addr)) {
            return false;
        }
        $max = strlen($net) * 8;
        $bits = $bits === null ? $max : (ctype_digit(trim($bits)) ? (int) $bits : -1);
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($net, 0, $bytes) !== substr($addr, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($net[$bytes]) & $mask) === (ord($addr[$bytes]) & $mask);
    }

    /**
     * Parses a list separated by commas, spaces or new lines. Throws UserError
     * naming the first entry that is not an address or range.
     *
     * @return list<string>
     */
    public static function parseList(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $entry) {
            if ($entry === '') {
                continue;
            }
            $probe = explode('/', $entry, 2)[0];
            if (@inet_pton($probe) === false || !self::contains($entry, $probe)) {
                throw new UserError('settings.error.ip_range', ['value' => $entry]);
            }
            $out[] = $entry;
        }

        return $out;
    }
}

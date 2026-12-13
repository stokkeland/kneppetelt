<?php

declare(strict_types=1);

namespace Kneppetelt\Auth;

/**
 * Password hashing (Argon2id) and the password policy.
 * See docs/plan/06-security.md ("Application crypto choices").
 */
final class Passwords
{
    /** Argon2id cost: 64 MiB memory, 3 passes, 1 thread. */
    public const OPTIONS = ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1];

    /** Longer inputs are refused so hashing cannot be used to burn CPU. */
    public const MAX_LENGTH = 1024;

    /** A real Argon2id hash of a random string, used to keep login timing equal for unknown users. */
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly int $minLength = 12,
        private readonly int $breakGlassMinLength = 20,
    ) {
    }

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, self::OPTIONS);
    }

    public function verify(string $password, ?string $hash): bool
    {
        if (strlen($password) > self::MAX_LENGTH) {
            return false;
        }
        if ($hash === null || $hash === '') {
            // Spend the same time as a real check, so response timing does not
            // reveal whether the account exists.
            self::$dummyHash ??= password_hash(random_bytes(16), PASSWORD_ARGON2ID, self::OPTIONS);
            password_verify($password, self::$dummyHash);

            return false;
        }

        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, self::OPTIONS);
    }

    /**
     * Checks a new password against the policy. Returns lang keys of the
     * problems found (empty when the password is acceptable).
     *
     * @return list<string>
     */
    public function problems(string $password, string $email, bool $breakGlass = false): array
    {
        $problems = [];
        $length = mb_strlen($password);
        $min = $breakGlass ? max($this->breakGlassMinLength, $this->minLength) : $this->minLength;

        if ($length < $min) {
            $problems[] = $breakGlass ? 'password.too_short_break_glass' : 'password.too_short';
        }
        if (strlen($password) > self::MAX_LENGTH) {
            $problems[] = 'password.too_long';
        }

        $lower = mb_strtolower($password);
        $local = mb_strtolower((string) strstr($email, '@', true));
        if ($local !== '' && mb_strlen($local) >= 3 && str_contains($lower, $local)) {
            $problems[] = 'password.contains_email';
        }
        if (str_contains($lower, 'kneppetelt')) {
            $problems[] = 'password.contains_product';
        }
        if (in_array($lower, self::common(), true) || count(array_unique(mb_str_split($password))) < 4) {
            $problems[] = 'password.too_common';
        }

        return $problems;
    }

    /** A strong random password, for the CLI to suggest. */
    public static function generate(int $length = 24): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.!';
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    /** @return list<string> */
    private static function common(): array
    {
        static $list = null;
        if ($list === null) {
            $lines = file(__DIR__ . '/common-passwords.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $list = $lines === false ? [] : array_map(static fn (string $l): string => mb_strtolower(trim($l)), $lines);
        }

        return $list;
    }
}

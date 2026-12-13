<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Application cryptography. See docs/plan/06-security.md.
 *
 * - Secrets at rest: XChaCha20-Poly1305 (libsodium AEAD) with the 256-bit app key.
 * - Token lookup: HMAC-SHA3-256 keyed with the 256-bit pepper, so a database
 *   leak alone does not reveal usable tokens or session cookies.
 * - Random tokens: 256 bits from random_bytes(), base64url-encoded.
 *
 * Symmetric only: nothing here needs replacing for post-quantum security.
 */
final class Crypto
{
    /** Prefix on every ciphertext, naming the key version, so keys can be rotated later. */
    private const VERSION = 'v1';

    private readonly string $key;
    private readonly string $pepper;

    public function __construct(string $keyBase64, string $pepperBase64)
    {
        $this->key = self::decodeKey($keyBase64, 'app.key');
        $this->pepper = self::decodeKey($pepperBase64, 'app.pepper');
    }

    public static function fromConfig(Config $config): self
    {
        return new self((string) $config->get('app.key', ''), (string) $config->get('app.pepper', ''));
    }

    /** Encrypts $plaintext. $context binds the ciphertext to its purpose (e.g. "totp:42"). */
    public function encrypt(string $plaintext, string $context = ''): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $context, $nonce, $this->key);

        return self::VERSION . ':' . self::base64url($nonce . $cipher);
    }

    /** Decrypts a value from encrypt(). Throws if it was tampered with or the context differs. */
    public function decrypt(string $encrypted, string $context = ''): string
    {
        [$version, $payload] = array_pad(explode(':', $encrypted, 2), 2, '');
        if ($version !== self::VERSION) {
            throw new \RuntimeException('Unknown encryption version.');
        }

        $raw = self::base64urlDecode($payload);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === null || strlen($raw) <= $nonceLength) {
            throw new \RuntimeException('Malformed encrypted value.');
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceLength),
            $context,
            substr($raw, 0, $nonceLength),
            $this->key,
        );
        if ($plain === false) {
            throw new \RuntimeException('Decryption failed: wrong key, wrong context or tampered data.');
        }

        return $plain;
    }

    /** Keyed hash used to store and look up tokens, codes and session IDs. 64 hex chars. */
    public function hash(string $value, string $purpose): string
    {
        return hash_hmac('sha3-256', $purpose . "\0" . $value, $this->pepper);
    }

    /**
     * A new unguessable token: 32 random bytes, base64url (43 characters).
     *
     * @param int<16, max> $bytes
     */
    public static function token(int $bytes = 32): string
    {
        return self::base64url(random_bytes($bytes));
    }

    /** A random numeric code with $digits digits, e.g. for emailed login codes. */
    public static function numericCode(int $digits = 6): string
    {
        return str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
    }

    public static function uuid(): string
    {
        // UUIDv7: 48-bit Unix time in milliseconds, then random bits. Sorts by creation time.
        $time = str_pad(dechex((int) floor(microtime(true) * 1000)), 12, '0', STR_PAD_LEFT);
        $random = bin2hex(random_bytes(10));
        $variant = dechex(0x8 | (hexdec($random[3]) & 0x3));

        return sprintf(
            '%s-%s-7%s-%s%s-%s',
            substr($time, 0, 8),
            substr($time, 8, 4),
            substr($random, 0, 3),
            $variant,
            substr($random, 4, 3),
            substr($random, 7, 12),
        );
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $text) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private static function decodeKey(string $base64, string $name): string
    {
        $raw = base64_decode($base64, true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException("{$name} must be 32 random bytes, base64-encoded. Run `bin/kneppetelt check`.");
        }

        return $raw;
    }
}

<?php

declare(strict_types=1);

namespace Kneppetelt\Auth\Sso;

use Firebase\JWT\JWT;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\UserError;

/**
 * Certificate credentials for Entra ID: Kneppetelt makes an RSA key and a
 * self-signed certificate. The admin uploads only the certificate (public)
 * to the app registration; the private key never leaves the server and is
 * stored encrypted with the provider's settings. To sign in, Kneppetelt
 * proves itself with a short-lived JWT signed by the key (a "client
 * assertion"), instead of sending a client secret.
 *
 * @phpstan-type Cert array{pem: string, key: string, sha1: string, sha256: string, expires: string}
 */
final class Certificates
{
    /** Entra accepts certificates valid for up to several years; two keeps rotation routine. */
    public const VALID_DAYS = 730;

    /**
     * A new 3072-bit RSA key and a self-signed certificate for it.
     *
     * @return Cert
     */
    public static function generate(string $commonName, int $days = self::VALID_DAYS): array
    {
        $options = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        $config = null;
        $key = @openssl_pkey_new($options);
        if ($key === false) {
            // Some systems (Windows) have no OpenSSL configuration file: use a minimal one.
            $config = (string) tempnam(sys_get_temp_dir(), 'knp-ossl');
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options['config'] = $config;
            $key = openssl_pkey_new($options);
        }
        try {
            if ($key === false) {
                throw new UserError('sso.error.certificate_failed');
            }
            $dn = ['commonName' => mb_substr($commonName, 0, 64)];
            $csr = openssl_csr_new($dn, $key, $options);
            $cert = $csr === false || $csr === true ? false : openssl_csr_sign($csr, null, $key, $days, $options, random_int(1, PHP_INT_MAX));
            if ($cert === false || !openssl_x509_export($cert, $pem) || !openssl_pkey_export($key, $keyPem, null, $options)) {
                throw new UserError('sso.error.certificate_failed');
            }
        } finally {
            if ($config !== null) {
                @unlink($config);
            }
        }

        return self::describe((string) $pem, (string) $keyPem);
    }

    /**
     * Fingerprints and expiry of a certificate, kept with its key.
     *
     * @return Cert
     */
    public static function describe(string $pem, string $keyPem): array
    {
        $info = openssl_x509_parse($pem);
        $sha1 = openssl_x509_fingerprint($pem, 'sha1', true);
        $sha256 = openssl_x509_fingerprint($pem, 'sha256', true);
        if (!is_array($info) || $sha1 === false || $sha256 === false) {
            throw new UserError('sso.error.certificate_failed');
        }

        return [
            'pem' => $pem,
            'key' => $keyPem,
            'sha1' => Crypto::base64url($sha1),
            'sha256' => Crypto::base64url($sha256),
            'expires' => gmdate('Y-m-d H:i:s', (int) ($info['validTo_time_t'] ?? 0)),
        ];
    }

    /** The thumbprint as the Entra portal shows it: SHA-1, upper-case hex. */
    public static function thumbprint(string $sha1Base64url): string
    {
        return strtoupper(bin2hex((string) Crypto::base64urlDecode($sha1Base64url)));
    }

    /**
     * The client assertion for the token request, valid for 10 minutes.
     *
     * @param Cert $cert
     */
    public static function clientAssertion(array $cert, string $tenantId, string $clientId): string
    {
        $now = time();

        return JWT::encode([
            'aud' => EntraClient::LOGIN_HOST . '/' . $tenantId . '/oauth2/v2.0/token',
            'iss' => $clientId,
            'sub' => $clientId,
            'jti' => Crypto::uuid(),
            'nbf' => $now,
            'iat' => $now,
            'exp' => $now + 600,
        ], $cert['key'], 'RS256', null, ['x5t' => $cert['sha1'], 'x5t#S256' => $cert['sha256']]);
    }
}

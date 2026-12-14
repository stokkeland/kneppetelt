<?php

declare(strict_types=1);

namespace Kneppetelt\Auth\Sso;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Kneppetelt\Core\HttpClient;
use Kneppetelt\Core\UserError;

/**
 * The OpenID Connect protocol for Microsoft Entra ID: authorization code flow
 * with PKCE, as a confidential client. Validates the ID token itself (RS256
 * signature from the tenant's published keys, issuer, audience, tenant,
 * nonce, lifetime). See docs/plan/04-auth-and-access.md.
 *
 * Only single-tenant use: the tenant is a GUID, never "common" or
 * "organizations", so tokens from other tenants are refused.
 */
final class EntraClient
{
    public const LOGIN_HOST = 'https://login.microsoftonline.com';

    /** Seconds of clock difference tolerated when checking token times. */
    private const LEEWAY = 120;

    /** How long the tenant's signing keys are cached. */
    private const JWKS_TTL = 86400;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $cacheDir,
    ) {
    }

    /**
     * The URL to send the browser to. $state, $nonce and $verifier must be
     * kept in the session and checked on return.
     *
     * @param array{tenant_id: string, client_id: string} $settings
     */
    public function authorizeUrl(array $settings, string $redirectUri, string $state, string $nonce, string $verifier): string
    {
        return self::LOGIN_HOST . '/' . rawurlencode($settings['tenant_id']) . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $settings['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'response_mode' => 'query',
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the authorization code for tokens and returns the validated ID
     * token's claims.
     *
     * The app proves itself with its certificate (a signed client assertion)
     * or, for older setups, its client secret.
     *
     * @param array{tenant_id: string, client_id: string, client_secret: string, credential?: string,
     *     cert?: array{pem: string, key: string, sha1: string, sha256: string, expires: string}|null} $settings
     * @return array<string, mixed>
     */
    public function redeem(array $settings, string $code, string $redirectUri, string $verifier, string $nonce): array
    {
        $response = $this->http->request(
            'POST',
            self::LOGIN_HOST . '/' . rawurlencode($settings['tenant_id']) . '/oauth2/v2.0/token',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            http_build_query(self::credentials($settings) + [
                'client_id' => $settings['client_id'],
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'code_verifier' => $verifier,
                'scope' => 'openid profile email',
            ], '', '&', PHP_QUERY_RFC3986),
        );
        $body = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($body) || !is_string($body['id_token'] ?? null)) {
            // The error code helps the admin (e.g. AADSTS7000215: wrong secret); it holds no secrets.
            $error = is_array($body) && is_string($body['error_description'] ?? null) ? strtok($body['error_description'], "\r\n") : '';
            throw new SsoException('token_exchange', ['status' => $response['status'], 'error' => (string) $error]);
        }

        return $this->validate($settings, $body['id_token'], $nonce);
    }

    /**
     * Validates an ID token and returns its claims.
     *
     * @param array{tenant_id: string, client_id: string} $settings
     * @return array<string, mixed>
     */
    public function validate(array $settings, string $idToken, string $nonce): array
    {
        $claims = $this->decode($settings['tenant_id'], $idToken, false);

        $tenant = strtolower($settings['tenant_id']);
        if (strtolower((string) ($claims['tid'] ?? '')) !== $tenant) {
            throw new SsoException('wrong_tenant');
        }
        if (($claims['iss'] ?? null) !== self::LOGIN_HOST . '/' . $tenant . '/v2.0') {
            throw new SsoException('wrong_issuer');
        }
        $audience = $claims['aud'] ?? null;
        if ($audience !== $settings['client_id'] && !(is_array($audience) && in_array($settings['client_id'], $audience, true))) {
            throw new SsoException('wrong_audience');
        }
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new SsoException('wrong_nonce');
        }
        if (!is_string($claims['oid'] ?? null) || $claims['oid'] === '') {
            throw new SsoException('no_oid');
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    private function decode(string $tenant, string $idToken, bool $refreshed): array
    {
        $keys = JWK::parseKeySet($this->keys($tenant, $refreshed), 'RS256');
        $before = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;
        try {
            $payload = JWT::decode($idToken, $keys);
        } catch (\UnexpectedValueException $e) {
            // Microsoft rotates signing keys: an unknown key id means "fetch the keys again", once.
            if (!$refreshed && str_contains($e->getMessage(), '"kid"')) {
                return $this->decode($tenant, $idToken, true);
            }
            throw new SsoException('invalid_token', ['reason' => $e->getMessage()]);
        } catch (\DomainException | \InvalidArgumentException $e) {
            throw new SsoException('invalid_token', ['reason' => $e->getMessage()]);
        } finally {
            JWT::$leeway = $before;
        }

        $claims = json_decode((string) json_encode($payload), true);

        return is_array($claims) ? $claims : throw new SsoException('invalid_token');
    }

    /**
     * The tenant's published signing keys, cached on disk.
     *
     * @return array<string, mixed>
     */
    private function keys(string $tenant, bool $refresh): array
    {
        $file = $this->cacheDir . '/entra-jwks-' . hash('sha256', $tenant) . '.json';
        if (!$refresh && is_file($file) && time() - (int) filemtime($file) < self::JWKS_TTL) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached) && isset($cached['keys'])) {
                return $cached;
            }
        }

        $url = self::LOGIN_HOST . '/' . rawurlencode($tenant) . '/discovery/v2.0/keys';
        $response = $this->http->request('GET', $url, ['Accept' => 'application/json']);
        $jwks = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($jwks) || !is_array($jwks['keys'] ?? null)) {
            throw new SsoException('keys_unavailable', ['status' => $response['status']]);
        }
        if (is_dir($this->cacheDir) || @mkdir($this->cacheDir, 0770, true)) {
            @file_put_contents($file, json_encode($jwks), LOCK_EX);
        }

        return $jwks;
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** Entra tenant and application ids are GUIDs. */
    public static function isGuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /** Throws if settings are incomplete. A certificate is checked when the provider is enabled. */
    public static function assertSettings(string $tenantId, string $clientId, string $credential, string $secret): void
    {
        if (!self::isGuid($tenantId)) {
            throw new UserError('sso.error.tenant');
        }
        if (!self::isGuid($clientId)) {
            throw new UserError('sso.error.client');
        }
        if ($credential === 'secret' && $secret === '') {
            throw new UserError('sso.error.secret');
        }
    }

    /**
     * The token request's credential fields: a signed client assertion, or the secret.
     *
     * @param array{tenant_id: string, client_id: string, client_secret: string, credential?: string,
     *     cert?: array{pem: string, key: string, sha1: string, sha256: string, expires: string}|null} $settings
     * @return array<string, string>
     */
    private static function credentials(array $settings): array
    {
        if (($settings['credential'] ?? 'secret') === 'certificate') {
            $cert = $settings['cert'] ?? null;
            if ($cert === null) {
                throw new SsoException('no_certificate');
            }

            return [
                'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                'client_assertion' => Certificates::clientAssertion($cert, $settings['tenant_id'], $settings['client_id']),
            ];
        }

        return ['client_secret' => $settings['client_secret']];
    }
}

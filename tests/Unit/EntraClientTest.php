<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Firebase\JWT\JWT;
use Kneppetelt\Auth\Sso\EntraClient;
use Kneppetelt\Auth\Sso\SsoException;
use PHPUnit\Framework\TestCase;

final class EntraClientTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private static string $privatePem = '';
    /** @var array<string, mixed> */
    private static array $jwks = [];
    private string $cache = '';

    public static function setUpBeforeClass(): void
    {
        // A minimal OpenSSL config, so key generation also works where none is installed (Windows).
        $config = (string) tempnam(sys_get_temp_dir(), 'knp-ossl');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem, null, ['config' => $config]);
        unlink($config);
        self::$privatePem = (string) $pem;
        $rsa = openssl_pkey_get_details($key)['rsa'] ?? [];
        self::$jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'kid' => 'key-1',
            'n' => JWT::urlsafeB64Encode((string) $rsa['n']), 'e' => JWT::urlsafeB64Encode((string) $rsa['e']),
        ]]];
    }

    protected function setUp(): void
    {
        $this->cache = str_replace('\\', '/', sys_get_temp_dir()) . '/knp-jwks-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cache . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->cache)) {
            rmdir($this->cache);
        }
    }

    /** @param array<string, mixed> $override */
    private function token(array $override = [], string $kid = 'key-1'): string
    {
        $now = time();

        return JWT::encode($override + [
            'iss' => 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'aud' => self::CLIENT,
            'tid' => self::TENANT,
            'oid' => '99999999-8888-7777-6666-555555555555',
            'preferred_username' => 'kim@example.com',
            'nonce' => 'the-nonce',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 3600,
        ], self::$privatePem, 'RS256', $kid);
    }

    private function client(?RoutingHttpClient $http = null): EntraClient
    {
        return new EntraClient($http ?? new RoutingHttpClient(['/discovery/v2.0/keys' => [200, (string) json_encode(self::$jwks)]]), $this->cache);
    }

    /** @return array{tenant_id: string, client_id: string, client_secret: string} */
    private function settings(): array
    {
        return ['tenant_id' => self::TENANT, 'client_id' => self::CLIENT, 'client_secret' => 'secret'];
    }

    public function testValidTokenGivesClaims(): void
    {
        $claims = $this->client()->validate($this->settings(), $this->token(), 'the-nonce');
        $this->assertSame('kim@example.com', $claims['preferred_username']);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function badTokens(): iterable
    {
        yield 'other tenant' => [['tid' => '00000000-0000-0000-0000-000000000000'], 'wrong_tenant'];
        yield 'other issuer' => [['iss' => 'https://sts.windows.net/' . self::TENANT . '/'], 'wrong_issuer'];
        yield 'other app' => [['aud' => '00000000-0000-0000-0000-000000000000'], 'wrong_audience'];
        yield 'replayed nonce' => [['nonce' => 'another'], 'wrong_nonce'];
        yield 'expired' => [['exp' => time() - 600, 'iat' => time() - 4000, 'nbf' => time() - 4000], 'invalid_token'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badTokens')]
    public function testBadTokensAreRefused(array $claims, string $reason): void
    {
        try {
            $this->client()->validate($this->settings(), $this->token($claims), 'the-nonce');
            $this->fail('Token accepted');
        } catch (SsoException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function testForgedSignatureIsRefused(): void
    {
        [$head, $body] = explode('.', $this->token());
        $forged = $head . '.' . $body . '.' . JWT::urlsafeB64Encode(str_repeat('x', 256));
        $this->expectException(SsoException::class);
        $this->client()->validate($this->settings(), $forged, 'the-nonce');
    }

    public function testRedeemSendsPkceVerifierAndValidates(): void
    {
        $http = new RoutingHttpClient([
            '/oauth2/v2.0/token' => [200, (string) json_encode(['id_token' => $this->token(), 'access_token' => 'x'])],
            '/discovery/v2.0/keys' => [200, (string) json_encode(self::$jwks)],
        ]);
        $redirect = 'https://files.example.com/login/sso/callback';
        $claims = $this->client($http)->redeem($this->settings(), 'the-code', $redirect, 'verifier-123', 'the-nonce');

        $this->assertSame('99999999-8888-7777-6666-555555555555', $claims['oid']);
        parse_str((string) $http->requests[0]['body'], $form);
        $this->assertSame('verifier-123', $form['code_verifier']);
        $this->assertSame('authorization_code', $form['grant_type']);
    }

    public function testTokenEndpointErrorIsReported(): void
    {
        $error = '{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret."}';
        $http = new RoutingHttpClient(['/oauth2/v2.0/token' => [401, $error]]);
        try {
            $this->client($http)->redeem($this->settings(), 'c', 'https://x/cb', 'v', 'n');
            $this->fail('No error');
        } catch (SsoException $e) {
            $this->assertSame('token_exchange', $e->reason);
            $this->assertStringContainsString('AADSTS7000215', (string) $e->details['error']);
        }
    }

    public function testAuthorizeUrlUsesPkceS256(): void
    {
        $url = $this->client()->authorizeUrl($this->settings(), 'https://x/cb', 'st', 'no', 'verifier');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(EntraClient::challenge('verifier'), $query['code_challenge']);
        $this->assertStringStartsWith('https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/authorize?', $url);
        // RFC 7636 appendix B test vector.
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', EntraClient::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function testCertificateSignsAClientAssertionInsteadOfASecret(): void
    {
        $cert = \Kneppetelt\Auth\Sso\Certificates::generate('Kneppetelt test', 30);
        $this->assertStringStartsWith('-----BEGIN CERTIFICATE-----', $cert['pem']);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{40}$/', \Kneppetelt\Auth\Sso\Certificates::thumbprint($cert['sha1']));
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($cert['expires'] . ' UTC'), 120);

        $http = new RoutingHttpClient([
            '/oauth2/v2.0/token' => [200, (string) json_encode(['id_token' => $this->token()])],
            '/discovery/v2.0/keys' => [200, (string) json_encode(self::$jwks)],
        ]);
        $settings = $this->settings() + ['credential' => 'certificate', 'cert' => $cert];
        $this->client($http)->redeem($settings, 'code', 'https://x/cb', 'verifier', 'the-nonce');

        parse_str((string) $http->requests[0]['body'], $form);
        $this->assertArrayNotHasKey('client_secret', $form);
        $this->assertSame('urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $form['client_assertion_type']);

        // The assertion is what Entra checks: signed by our key, for this app and tenant's token endpoint.
        $assertion = $form['client_assertion'] ?? null;
        $this->assertIsString($assertion);
        $public = openssl_pkey_get_public($cert['pem']);
        $this->assertNotFalse($public);
        $claims = (array) JWT::decode($assertion, new \Firebase\JWT\Key($public, 'RS256'));
        $this->assertSame(self::CLIENT, $claims['iss']);
        $this->assertSame(self::CLIENT, $claims['sub']);
        $this->assertSame('https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/token', $claims['aud']);
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $assertion)[0]), true);
        $this->assertSame($cert['sha256'], $header['x5t#S256'] ?? null);
        $this->assertSame($cert['sha1'], $header['x5t'] ?? null);
    }
}

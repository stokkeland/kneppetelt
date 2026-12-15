<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\ApiTokenService;
use Kneppetelt\Cli\Application;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Users\UserService;

final class TokensAndCliTest extends FilesTestCase
{
    private function tokens(): ApiTokenService
    {
        return $this->app->services->get(ApiTokenService::class);
    }

    private function token(string $who, string $scope = 'write'): string
    {
        return $this->tokens()->create($this->users[$who], 'test', $scope, 30, Actor::cli())['token'];
    }

    /**
     * Runs bin/kneppetelt with $args against the test app.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string} exit code and all output
     */
    private function cli(array $args): array
    {
        $out = fopen('php://memory', 'w+b');
        $in = fopen('php://memory', 'r');
        $this->assertNotFalse($out);
        $this->assertNotFalse($in);
        $code = (new Application($this->app->root, $this->app))->run(['kneppetelt', ...$args], new Output($out, $out, $in));
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }

    /** @param array<string, string> $server */
    private function api(string $method, string $path, array $server = []): \Kneppetelt\Core\Response
    {
        $request = new Request($method, $path, [], [], $server + ['REMOTE_ADDR' => '203.0.113.5']);
        $request->body = $this->stream('{}');

        return $this->app->handle($request);
    }

    public function testTokensAuthenticateUntilRevokedOrDisabled(): void
    {
        $created = $this->tokens()->create($this->users['contributor'], 'Backup', 'write', 30, Actor::cli());
        $this->assertStringStartsWith('knp_', $created['token']);
        $raw = (string) $this->app->db?->fetchValue('SELECT token_hash FROM api_tokens');
        $this->assertStringNotContainsString(substr($created['token'], 4), $raw, 'only a hash is stored');

        $found = $this->tokens()->authenticate($created['token']);
        $this->assertSame($this->users['contributor']->id, $found['user']->id ?? null);
        $this->assertNull($this->tokens()->authenticate($created['token'] . 'x'));

        // Someone else cannot revoke it; the owner can.
        try {
            $this->tokens()->revoke($this->users['viewer'], $created['uuid'], Actor::cli());
            $this->fail('Revoked by another user');
        } catch (UserError $e) {
            $this->assertSame('token.error.not_found', $e->key);
        }
        $this->tokens()->revoke($this->users['contributor'], $created['uuid'], Actor::cli());
        $this->assertNull($this->tokens()->authenticate($created['token']));

        $other = $this->token('viewer');
        $this->app->services->get(UserService::class)->setDisabled($this->users['viewer'], true, Actor::cli());
        $this->assertNull($this->tokens()->authenticate($other), 'a disabled owner disables the token');

        $this->app->db?->execute("UPDATE api_tokens SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND");
        $this->assertSame([], $this->tokens()->liveFor($this->users['contributor']->id));
    }

    public function testBearerTokensWorkOnlyOnTheApi(): void
    {
        $write = $this->token('contributor');
        $read = $this->token('contributor', 'read');

        $this->assertSame(401, $this->api('POST', '/api/uploads', ['HTTP_AUTHORIZATION' => 'Bearer knp_nonsense'])->status());
        $this->assertSame(401, $this->api('GET', '/app', ['HTTP_AUTHORIZATION' => 'Bearer ' . $write])->status());
        $this->assertSame(403, $this->api('POST', '/api/uploads', ['HTTP_AUTHORIZATION' => 'Bearer ' . $read])->status());

        // A write token passes authentication and CSRF; the request then fails on its (empty) content.
        $response = $this->api('POST', '/api/uploads', ['HTTP_AUTHORIZATION' => 'Bearer ' . $write]);
        $this->assertSame(422, $response->status());
        $this->assertSame(403, $this->api('POST', '/api/uploads')->status(), 'without a token, the CSRF check still applies');
    }

    public function testCliStaffActionsNeedATokenAndActAsItsOwner(): void
    {
        [$code, $out] = $this->cli(['share:list']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('personal API token', $out);

        $local = tempnam(sys_get_temp_dir(), 'knp-cli');
        file_put_contents((string) $local, 'quarterly numbers');
        $token = $this->token('contributor');
        [$code, $out] = $this->cli(['file:upload', 'std', (string) $local, '--name=q3.txt', '--token=' . $token]);
        unlink((string) $local);
        $this->assertSame(0, $code, $out);
        $item = $this->app->services->get(ItemRepository::class)->childByName($this->standard->id, null, 'q3.txt');
        $this->assertNotNull($item);
        $this->assertSame($this->users['contributor']->id, $item->uploadedBy);
        $this->assertSame('quarterly numbers', $this->read($item));

        [$code, $out] = $this->cli(['share:create', 'std/q3.txt', '--mode=public', '--title=Q3', '--json', '--token=' . $token]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('/s/', $out);
        [$code, $out] = $this->cli(['share:list', '--json', '--token=' . $token]);
        $this->assertStringContainsString('"title": "Q3"', $out);

        // Viewers may not upload; read-only tokens may not change anything.
        [$code] = $this->cli(['file:upload', 'std', __FILE__, '--token=' . $this->token('viewer')]);
        $this->assertSame(1, $code);
        [$code, $out] = $this->cli(['share:create', 'std/q3.txt', '--mode=public', '--title=X', '--token=' . $this->token('contributor', 'read')]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('read-only', $out);
    }

    public function testCliAdminActionsNeedAnAdminToken(): void
    {
        [$code, $out] = $this->cli(['group:create', 'Board', '--token=' . $this->token('manager')]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('administrator', $out);

        [$code] = $this->cli(['group:create', 'Board', '--token=' . $this->token('admin')]);
        $this->assertSame(0, $code);
        [$code] = $this->cli(['group:add-member', 'Board', 'viewer@example.test']);
        $this->assertSame(0, $code, 'the local system may act without a token');
        [$code, $out] = $this->cli(['group:members', 'Board', '--json']);
        $this->assertStringContainsString('viewer@example.test', $out);
        [$code, $out] = $this->cli(['space:grant', 'std', 'Board']);
        $this->assertSame(1, $code, 'a role is required');
        [$code, $out] = $this->cli(['space:grant', 'std', 'Board', 'manager']);
        $this->assertSame(0, $code, $out);

        [$code, $out] = $this->cli(['user:update', 'viewer@example.test', '--type=admin', '--token=' . $this->token('admin')]);
        $this->assertSame(0, $code, $out);
        [$code] = $this->cli(['user:password', 'viewer@example.test', '--token=' . $this->token('admin')]);
        $this->assertSame(1, $code, 'passwords are set only at the server');

        $rows = $this->app->db?->fetchAll("SELECT actor_label FROM audit_log WHERE action = 'group.create' ORDER BY id DESC") ?? [];
        $this->assertSame('admin@example.test', $rows[0]['actor_label'] ?? null, 'audited as the token owner');
    }

    public function testSettingsShowWhereEachValueComesFrom(): void
    {
        [, $out] = $this->cli(['settings:list']);
        $this->assertMatchesRegularExpression('/^D  links\.default_ttl_days\s+30\r?$/m', $out);

        [$code] = $this->cli(['settings:set', 'links.default_ttl_days', '9']);
        $this->assertSame(0, $code);
        [, $out] = $this->cli(['settings:list', '--json']);
        $this->assertStringContainsString('"source": "stored"', $out);
        [, $out] = $this->cli(['settings:list']);
        $this->assertMatchesRegularExpression('/^S  links\.default_ttl_days\s+9\r?$/m', $out);

        [$code] = $this->cli(['settings:reset', 'links.default_ttl_days']);
        $this->assertSame(0, $code);
        $this->assertSame(30, $this->app->settings->get('links.default_ttl_days'));
        $this->assertSame('default', $this->app->settings->source('links.default_ttl_days'));
    }

    public function testSettingsDocDescribesEverySetting(): void
    {
        [$code, $out] = $this->cli(['settings:list', '--doc', '--json']);
        $this->assertSame(0, $code);
        $docs = json_decode($out, true);
        $this->assertIsArray($docs);
        foreach ($docs as $key => $doc) {
            $this->assertNotNull($doc['label'], "{$key} has no label in lang/en.php");
            $this->assertNotNull($doc['help'], "{$key} has no help text in lang/en.php");
        }

        $this->cli(['settings:set', 'links.default_ttl_days', '9']);
        [$code, $out] = $this->cli(['settings:get', 'links.default_ttl_days', '--doc']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Link lifetime, standard files (days)', $out);
        $this->assertStringContainsString('whole number from 1 to 3650', $out);
        $this->assertMatchesRegularExpression('/Default:\s+30/', $out);
        $this->assertStringContainsString('settings:reset links.default_ttl_days', $out);

        [$code, $out] = $this->cli(['settings:doc', 'mail.resend_api_key']);
        $this->assertStringContainsString('never shown', $out);

        [$code, $out] = $this->cli(['settings:doc', 'link.default_ttl']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Did you mean: links.default_ttl_days', $out);
    }

    public function testConfigListShowsFileSettingsWithoutSecrets(): void
    {
        [$code, $out] = $this->cli(['config:list']);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^L  db\.password\s+\(set, hidden\)\r?$/m', $out);
        $this->assertMatchesRegularExpression('/^D  scan\.timeout_seconds\s+300\r?$/m', $out);
        $this->assertStringNotContainsString((string) $this->app->config->get('db.password'), $out);
        $this->assertStringNotContainsString((string) $this->app->config->get('app.key'), $out);
        $this->assertStringNotContainsString('links.default_ttl_days', $out, 'runtime settings are under settings:list');

        [$code, $out] = $this->cli(['config:doc', 'scan.socket']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString("'scan' => ['socket' =>", $out);
        [, $out] = $this->cli(['config:doc', 'links.default_ttl_days']);
        $this->assertStringContainsString('settings:doc links.default_ttl_days', $out);

        [$code, $out] = $this->cli(['config:list', '--token=' . $this->token('admin')]);
        $this->assertSame(1, $code, 'the file holds the database login: server only');
    }
}

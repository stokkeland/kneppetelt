<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Migrator;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Storage\Drivers\LocalStorage;
use Kneppetelt\Storage\StorageService;
use Kneppetelt\Users\UserRepository;

/**
 * Migrations 0013-0015 move roles from memberships to space grants. Nobody's access may
 * change, and whoever managed a group must still manage it.
 */
final class SpaceRolesMigrationTest extends IntegrationTestCase
{
    private string $oldMigrations = '';

    protected function tearDown(): void
    {
        if ($this->oldMigrations !== '') {
            (new LocalStorage(dirname($this->oldMigrations)))->deleteFolder(basename($this->oldMigrations));
        }
    }

    public function testEveryoneKeepsTheSameAccess(): void
    {
        $db = $this->app->db ?? throw new \LogicException();
        $this->goBackToOldSchema($db);
        $services = $this->app->services;
        $cli = Actor::cli();
        $groups = $services->get(GroupRepository::class);
        $users = $services->get(UserRepository::class);
        $storage = $services->get(StorageService::class)->create('Disk', 'local', ['root' => str_replace('\\', '/', $this->oldMigrations)], $cli);

        $people = [];
        foreach (['ann', 'bob', 'cat', 'dan', 'eve'] as $name) {
            $people[$name] = $users->insert("{$name}@example.com", $name, 'staff', 'active');
        }
        $spaces = [];
        foreach (['one', 'two', 'three'] as $slug) {
            $spaces[$slug] = $services->get(SpaceService::class)->create(['name' => $slug, 'slug' => $slug, 'description' => '',
                'storage_id' => $storage['id'], 'root_path' => '', 'kind' => 'share', 'classification' => 'standard', 'quota_gb' => ''], $cli);
        }

        // [members, spaces]
        $long = str_repeat('Long name ', 10);
        $old = [
            'Same' => [['ann' => 'contributor', 'bob' => 'contributor'], ['one']],
            'Mixed' => [['ann' => 'manager', 'bob' => 'viewer', 'cat' => 'contributor'], ['one', 'two']],
            'Unordered' => [['bob' => 'manager', 'cat' => 'viewer', 'dan' => 'owned_only'], ['two', 'three']],
            trim($long) => [['dan' => 'manager', 'eve' => 'owned_only'], ['one']],
            'No members' => [[], ['three']],
            'No spaces' => [['eve' => 'manager', 'dan' => 'viewer'], []],
            'Mixed – Managers' => [[], []],
        ];
        $ids = [];
        foreach ($old as $name => [$members, $opens]) {
            $ids[$name] = $groups->insert($name, null);
            foreach ($members as $who => $role) {
                $db->execute(
                    'INSERT INTO group_members (group_id, user_id, role, created_at, updated_at)
                     VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                    [$ids[$name], $people[$who]->id, $role],
                );
            }
            foreach ($opens as $slug) {
                $db->execute(
                    'INSERT INTO space_grants (space_id, group_id, created_at) VALUES (?, ?, UTC_TIMESTAMP())',
                    [$spaces[$slug]->id, $ids[$name]],
                );
            }
        }
        $provider = $services->get(ProviderService::class)->save(null, [
            'name' => 'Microsoft', 'tenant_id' => '11111111-2222-3333-4444-555555555555',
            'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'client_secret' => 'top-secret', 'enabled' => true,
        ], $cli);
        $db->execute(
            'INSERT INTO provisioning_rules
                (uuid, provider_id, priority, match_domains, match_group_id, default_groups, enabled, created_at, updated_at)
             VALUES (?, ?, 1, ?, NULL, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            ['11111111-0000-0000-0000-000000000000', $provider['id'], 'example.com', json_encode([
                ['group_id' => $ids['Mixed'], 'role' => 'contributor'], ['group_id' => $ids['Same'], 'role' => 'contributor'],
            ])],
        );

        $before = [];
        foreach ($people as $who => $user) {
            foreach ($spaces as $slug => $space) {
                $roles = array_column($db->fetchAll(
                    'SELECT DISTINCT gm.role FROM space_grants sg JOIN group_members gm ON gm.group_id = sg.group_id
                     WHERE sg.space_id = ? AND gm.user_id = ?',
                    [$space->id, $user->id],
                ), 'role');
                $before[$who][$slug] = Policy::effective(array_map(strval(...), $roles));
            }
        }

        (new Migrator($db, $this->app->root . '/migrations'))->migrate();

        $policy = new Policy($db);
        $after = [];
        foreach ($people as $who => $user) {
            foreach ($spaces as $slug => $space) {
                $after[$who][$slug] = $policy->roles($user, $space);
            }
        }
        $this->assertSame($before, $after);
        $this->assertSame(['viewer', 'owned_only'], Policy::effective(['owned_only', 'viewer']));

        // Who manages which group stays the same, and members stay members.
        foreach ($old as $name => [$members]) {
            foreach ($members as $who => $role) {
                $this->assertSame($role === 'manager' ? 'manager' : 'member', $groups->role($ids[$name], $people[$who]->id), "{$who} in {$name}");
            }
        }

        $names = array_column($groups->all(), 'spaces', 'name');
        $this->assertCount(7 + 2 + 3 + 1, $names, 'one new group per extra role');
        $this->assertArrayHasKey('Mixed – Contributors', $names);
        $this->assertArrayHasKey('Mixed – Managers 2', $names, 'an existing name is not reused');
        $this->assertSame(0, (int) $names['Unordered'], 'viewer and own files only cannot share one role');
        $one = array_column($services->get(SpaceRepository::class)->grantedGroups($spaces['one']), 'role', 'name');
        $this->assertSame('contributor', $one['Same']);
        $this->assertSame('viewer', $one['Mixed']);

        // The rule gives new people the same access as before.
        $contributors = $groups->findByName('Mixed – Contributors') ?? throw new \LogicException();
        $this->assertSame([
            ['group_id' => $ids['Mixed'], 'role' => 'member'],
            ['group_id' => $contributors['id'], 'role' => 'member'],
            ['group_id' => $ids['Same'], 'role' => 'member'],
        ], $services->get(ProviderService::class)->rules($provider['id'])[0]['default_groups']);

        $this->assertSame(5, (int) $db->fetchValue("SELECT COUNT(*) FROM audit_log WHERE action = 'group.roles_converted'"));
        $this->assertTrue((new AuditLog($db))->verify()['ok']);

        // Running the conversion again changes nothing.
        $convert = require $this->app->root . '/migrations/0014_space_roles_data.php';
        $this->assertIsCallable($convert);
        $convert($db);
        $this->assertSame($names, array_column($groups->all(), 'spaces', 'name'));
    }

    private function goBackToOldSchema(Database $db): void
    {
        $this->oldMigrations = sys_get_temp_dir() . '/knp-mig-' . bin2hex(random_bytes(4));
        mkdir($this->oldMigrations);
        foreach (glob($this->app->root . '/migrations/*') ?: [] as $file) {
            if (basename($file) < '0013') {
                copy($file, $this->oldMigrations . '/' . basename($file));
            }
        }
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->fetchAll('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $row) {
            $db->pdo()->exec('DROP TABLE `' . $row['t'] . '`');
        }
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        (new Migrator($db, $this->oldMigrations))->migrate();
    }
}

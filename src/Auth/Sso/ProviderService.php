<?php

declare(strict_types=1);

namespace Kneppetelt\Auth\Sso;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;

/**
 * Sign-in providers (Entra ID) and their just-in-time provisioning rules.
 * Provider settings, including the client secret, are stored encrypted.
 *
 * @phpstan-type Provider array{id: int, uuid: string, type: string, name: string, enabled: bool,
 *     settings: array{tenant_id: string, client_id: string, client_secret: string}}
 * @phpstan-type Rule array{id: int, uuid: string, provider_id: int, priority: int, domains: list<string>,
 *     group_id: ?string, default_groups: list<array{group_id: int, role: string}>, enabled: bool}
 */
final class ProviderService
{
    public const TYPES = ['entra'];

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly GroupRepository $groups,
        private readonly AuditLog $audit,
    ) {
    }

    /** @return list<Provider> */
    public function all(): array
    {
        return array_map($this->shape(...), $this->db->fetchAll('SELECT * FROM auth_providers ORDER BY name'));
    }

    /** @return list<Provider> */
    public function enabled(): array
    {
        return array_values(array_filter($this->all(), static fn (array $p): bool => $p['enabled']));
    }

    /** @return Provider|null */
    public function findByUuid(string $uuid): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM auth_providers WHERE uuid = ?', [$uuid]);

        return $row === null ? null : $this->shape($row);
    }

    /** @return Provider|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM auth_providers WHERE id = ?', [$id]);

        return $row === null ? null : $this->shape($row);
    }

    /**
     * Creates or updates an Entra provider. An empty secret on update keeps the current one.
     *
     * @param Provider|null $provider
     * @param array{name: string, tenant_id: string, client_id: string, client_secret: string, enabled: bool} $in
     * @return Provider
     */
    public function save(?array $provider, array $in, Actor $actor): array
    {
        $name = trim($in['name']);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('sso.error.name');
        }
        $secret = trim($in['client_secret']);
        if ($secret === '' && $provider !== null) {
            $secret = $provider['settings']['client_secret'];
        }
        $settings = [
            'tenant_id' => strtolower(trim($in['tenant_id'])),
            'client_id' => strtolower(trim($in['client_id'])),
            'client_secret' => $secret,
        ];
        EntraClient::assertSettings($settings['tenant_id'], $settings['client_id'], $settings['client_secret']);
        $sealed = $this->crypto->encrypt((string) json_encode($settings), 'auth-provider');

        if ($provider === null) {
            $uuid = Crypto::uuid();
            $this->db->execute(
                "INSERT INTO auth_providers (uuid, type, name, settings_enc, enabled, created_at, updated_at)
                 VALUES (?, 'entra', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$uuid, $name, $sealed, $in['enabled'] ? 1 : 0],
            );
            $this->audit->record($actor, 'sso.provider_create', 'auth_provider', $uuid, [
                'name' => $name, 'tenant_id' => $settings['tenant_id'], 'client_id' => $settings['client_id'],
            ]);
        } else {
            $uuid = $provider['uuid'];
            $this->db->execute(
                'UPDATE auth_providers SET name = ?, settings_enc = ?, enabled = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                [$name, $sealed, $in['enabled'] ? 1 : 0, $provider['id']],
            );
            $this->audit->record($actor, 'sso.provider_update', 'auth_provider', $uuid, [
                'name' => $name, 'tenant_id' => $settings['tenant_id'], 'client_id' => $settings['client_id'],
                'secret_changed' => $secret !== $provider['settings']['client_secret'], 'enabled' => $in['enabled'],
            ]);
        }

        return $this->findByUuid($uuid) ?? throw new \RuntimeException('Provider save failed.');
    }

    /**
     * Deletes a provider, its rules and its linked identities (the users stay).
     *
     * @param Provider $provider
     */
    public function delete(array $provider, Actor $actor): void
    {
        $this->db->execute('DELETE FROM auth_providers WHERE id = ?', [$provider['id']]);
        $this->audit->record($actor, 'sso.provider_delete', 'auth_provider', $provider['uuid'], ['name' => $provider['name']]);
    }

    /** @return list<Rule> rules in the order they are tried */
    public function rules(int $providerId): array
    {
        return array_map(
            $this->shapeRule(...),
            $this->db->fetchAll('SELECT * FROM provisioning_rules WHERE provider_id = ? ORDER BY priority, id', [$providerId]),
        );
    }

    /**
     * Adds a provisioning rule. $groups maps group uuid => role.
     *
     * @param Provider $provider
     * @param array<string, string> $groups
     * @return Rule
     */
    public function addRule(array $provider, string $domains, string $groupId, array $groups, int $priority, Actor $actor): array
    {
        $list = self::parseDomains($domains);
        $groupId = strtolower(trim($groupId));
        if ($groupId !== '' && !EntraClient::isGuid($groupId)) {
            throw new UserError('sso.error.group_id');
        }
        $memberships = [];
        $names = [];
        foreach ($groups as $groupUuid => $role) {
            if ($role === '') {
                continue;
            }
            $group = $this->groups->findByUuid($groupUuid);
            if ($group === null || !in_array($role, GroupRepository::ROLES, true)) {
                throw new UserError('group.error.role');
            }
            $memberships[] = ['group_id' => $group['id'], 'role' => $role];
            $names[] = $group['name'] . ':' . $role;
        }

        $uuid = Crypto::uuid();
        $this->db->execute(
            'INSERT INTO provisioning_rules
                (uuid, provider_id, priority, match_domains, match_group_id, default_groups, enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                $uuid, $provider['id'], max(0, min(10000, $priority)), implode(',', $list),
                $groupId === '' ? null : $groupId, json_encode($memberships),
            ],
        );
        $this->audit->record($actor, 'sso.rule_create', 'provisioning_rule', $uuid, [
            'provider' => $provider['name'], 'domains' => $list, 'entra_group' => $groupId, 'groups' => $names,
        ]);

        return $this->findRule($uuid) ?? throw new \RuntimeException('Rule save failed.');
    }

    /** @return Rule|null */
    public function findRule(string $uuid): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM provisioning_rules WHERE uuid = ?', [$uuid]);

        return $row === null ? null : $this->shapeRule($row);
    }

    /** @param Rule $rule */
    public function setRuleEnabled(array $rule, bool $enabled, Actor $actor): void
    {
        $this->db->execute('UPDATE provisioning_rules SET enabled = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$enabled ? 1 : 0, $rule['id']]);
        $this->audit->record($actor, $enabled ? 'sso.rule_enable' : 'sso.rule_disable', 'provisioning_rule', $rule['uuid']);
    }

    /** @param Rule $rule */
    public function deleteRule(array $rule, Actor $actor): void
    {
        $this->db->execute('DELETE FROM provisioning_rules WHERE id = ?', [$rule['id']]);
        $this->audit->record($actor, 'sso.rule_delete', 'provisioning_rule', $rule['uuid'], ['domains' => $rule['domains']]);
    }

    /** @return list<array<string, mixed>> identities linked to a user, with the provider name */
    public function identitiesOf(int $userId): array
    {
        return $this->db->fetchAll(
            'SELECT i.*, p.name AS provider_name FROM user_identities i JOIN auth_providers p ON p.id = i.provider_id
             WHERE i.user_id = ? ORDER BY p.name',
            [$userId],
        );
    }

    /** Removes the link between a user and an external identity; the next sign-in matches by email again. */
    public function unlink(int $userId, int $identityId, string $userUuid, Actor $actor): void
    {
        $row = $this->db->fetchOne('SELECT * FROM user_identities WHERE id = ? AND user_id = ?', [$identityId, $userId]);
        if ($row === null) {
            throw new UserError('files.error.not_found');
        }
        $this->db->execute('DELETE FROM user_identities WHERE id = ?', [$identityId]);
        $this->audit->record($actor, 'sso.identity_unlink', 'user', $userUuid, ['upn' => $row['upn']]);
    }

    /** @return list<string> lower-case domains, at least one */
    public static function parseDomains(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($text)) ?: [] as $domain) {
            $domain = ltrim(trim($domain), '@');
            if ($domain === '') {
                continue;
            }
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                throw new UserError('sso.error.domain', ['domain' => $domain]);
            }
            $out[$domain] = true;
        }
        if ($out === []) {
            throw new UserError('sso.error.no_domains');
        }

        return array_keys($out);
    }

    /**
     * @param array<string, mixed> $row
     * @return Provider
     */
    private function shape(array $row): array
    {
        $settings = json_decode($this->crypto->decrypt((string) $row['settings_enc'], 'auth-provider'), true);
        $settings = is_array($settings) ? $settings : [];

        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'enabled' => (bool) $row['enabled'],
            'settings' => [
                'tenant_id' => (string) ($settings['tenant_id'] ?? ''),
                'client_id' => (string) ($settings['client_id'] ?? ''),
                'client_secret' => (string) ($settings['client_secret'] ?? ''),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return Rule
     */
    private function shapeRule(array $row): array
    {
        $groups = [];
        $decoded = json_decode((string) $row['default_groups'], true);
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            if (is_array($entry) && isset($entry['group_id'], $entry['role'])) {
                $groups[] = ['group_id' => (int) $entry['group_id'], 'role' => (string) $entry['role']];
            }
        }

        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'provider_id' => (int) $row['provider_id'],
            'priority' => (int) $row['priority'],
            'domains' => array_values(array_filter(explode(',', (string) $row['match_domains']))),
            'group_id' => $row['match_group_id'] === null ? null : (string) $row['match_group_id'],
            'default_groups' => $groups,
            'enabled' => (bool) $row['enabled'],
        ];
    }
}

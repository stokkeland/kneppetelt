<?php

declare(strict_types=1);

namespace Kneppetelt\Storage;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\HttpClient;
use Kneppetelt\Core\UserError;
use Kneppetelt\Modules\ModuleRegistry;
use Kneppetelt\Storage\Drivers\AzureBlobStorage;
use Kneppetelt\Storage\Drivers\LocalStorage;

/**
 * Storage backends: create and update them (admin), and build their drivers.
 *
 * A storage is an array: {id, uuid, name, driver, settings}. Settings are
 * stored encrypted, because they hold Azure account keys.
 *   local:      {root}
 *   azure_blob: {account, container, key, endpoint?}
 */
final class StorageService
{
    /** @var array<int, StorageDriver> */
    private array $drivers = [];

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly HttpClient $http,
        private readonly ModuleRegistry $modules,
        private readonly AuditLog $audit,
        private readonly string $webRoot,
    ) {
    }

    /** @return list<array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}> */
    public function all(): array
    {
        return array_map(fn (array $r): array => $this->shape($r), $this->db->fetchAll('SELECT * FROM storages ORDER BY name'));
    }

    /** @return array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM storages WHERE id = ?', [$id]);

        return $row === null ? null : $this->shape($row);
    }

    /** @return array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}|null */
    public function findByUuid(string $uuid): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM storages WHERE uuid = ?', [$uuid]);

        return $row === null ? null : $this->shape($row);
    }

    /** The driver for storage $id, built once per request. */
    public function driver(int $id): StorageDriver
    {
        if (isset($this->drivers[$id])) {
            return $this->drivers[$id];
        }
        $storage = $this->find($id) ?? throw new StorageException("Storage {$id} does not exist.");
        if ($storage['settings'] === []) {
            throw new StorageException(
                "The settings of storage \"{$storage['name']}\" cannot be decrypted. Was app.key changed? Save the storage again.",
            );
        }
        if (!$this->modules->isEnabled('storage.' . $storage['driver'])) {
            throw new StorageException("The {$storage['driver']} storage module is disabled.");
        }

        return $this->drivers[$id] = $this->build($storage['driver'], $storage['settings']);
    }

    /**
     * Validates settings, tests the backend, and saves a new storage.
     *
     * @param array<string, string> $settings
     * @return array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}
     */
    public function create(string $name, string $driver, array $settings, Actor $actor): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('storage.error.name');
        }
        if ($this->db->fetchValue('SELECT 1 FROM storages WHERE name = ?', [$name]) !== null) {
            throw new UserError('storage.error.name_taken');
        }
        $settings = $this->validate($driver, $settings);

        $uuid = Crypto::uuid();
        $this->db->execute(
            'INSERT INTO storages (uuid, name, driver, settings_enc, created_at, updated_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$uuid, $name, $driver, $this->seal($uuid, $settings)],
        );
        $this->audit->record($actor, 'storage.create', 'storage', $uuid, ['name' => $name, 'driver' => $driver] + self::redact($settings));

        return $this->findByUuid($uuid) ?? throw new \RuntimeException('Storage insert failed.');
    }

    /**
     * Changes settings. An empty Azure key keeps the current key.
     *
     * @param array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>} $storage
     * @param array<string, string> $settings
     */
    public function update(array $storage, string $name, array $settings, Actor $actor): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('storage.error.name');
        }
        if ($this->db->fetchValue('SELECT 1 FROM storages WHERE name = ? AND id <> ?', [$name, $storage['id']]) !== null) {
            throw new UserError('storage.error.name_taken');
        }
        if (($settings['key'] ?? '') === '' && isset($storage['settings']['key'])) {
            $settings['key'] = $storage['settings']['key'];
        }
        $settings = $this->validate($storage['driver'], $settings);

        $this->db->execute(
            'UPDATE storages SET name = ?, settings_enc = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$name, $this->seal($storage['uuid'], $settings), $storage['id']],
        );
        unset($this->drivers[$storage['id']]);
        $this->audit->record($actor, 'storage.update', 'storage', $storage['uuid'], ['name' => $name] + self::redact($settings));
    }

    /** Tests a saved storage. Returns null when it works, or the problem. */
    public function test(int $id): ?string
    {
        try {
            $this->driver($id)->check();

            return null;
        } catch (StorageException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, string>
     */
    private function validate(string $driver, array $settings): array
    {
        if (!in_array($driver, ['local', 'azure_blob'], true)) {
            throw new UserError('storage.error.driver');
        }
        if (!$this->modules->isEnabled('storage.' . $driver)) {
            throw new UserError('storage.error.module_disabled');
        }

        if ($driver === 'local') {
            $root = rtrim(str_replace('\\', '/', trim($settings['root'] ?? '')), '/');
            if (!self::isAbsolute($root)) {
                throw new UserError('storage.error.root_absolute');
            }
            $real = realpath($root);
            if ($real === false || !is_dir($real)) {
                throw new UserError('storage.error.root_missing', ['path' => $root]);
            }
            $real = str_replace('\\', '/', $real);
            $web = str_replace('\\', '/', (string) realpath($this->webRoot));
            if ($web !== '' && (str_starts_with($real . '/', $web . '/') || str_starts_with($web . '/', $real . '/'))) {
                // Inside the web root files could be served directly; containing it would expose the app.
                throw new UserError('storage.error.root_in_webroot');
            }
            $clean = ['root' => $real];
        } else {
            $clean = [
                'account' => strtolower(trim($settings['account'] ?? '')),
                'container' => strtolower(trim($settings['container'] ?? '')),
                'key' => trim($settings['key'] ?? ''),
            ];
            $endpoint = trim($settings['endpoint'] ?? '');
            if ($endpoint !== '') {
                if (!HttpClient::allowedUrl($endpoint)) {
                    throw new UserError('storage.error.endpoint');
                }
                $clean['endpoint'] = rtrim($endpoint, '/');
            }
        }

        try {
            $this->build($driver, $clean)->check();
        } catch (StorageException $e) {
            throw new UserError('storage.error.check_failed', ['error' => $e->getMessage()]);
        }

        return $clean;
    }

    /** @param array<string, string> $settings */
    private function build(string $driver, array $settings): StorageDriver
    {
        return match ($driver) {
            'local' => new LocalStorage($settings['root'] ?? ''),
            'azure_blob' => new AzureBlobStorage(
                $this->http,
                $settings['account'] ?? '',
                $settings['key'] ?? '',
                $settings['container'] ?? '',
                ($settings['endpoint'] ?? '') === '' ? null : $settings['endpoint'],
            ),
            default => throw new StorageException("Unknown storage driver {$driver}."),
        };
    }

    /** @param array<string, string> $settings */
    private function seal(string $uuid, array $settings): string
    {
        return $this->crypto->encrypt(json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'storage:' . $uuid);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}
     */
    private function shape(array $row): array
    {
        try {
            $settings = json_decode($this->crypto->decrypt((string) $row['settings_enc'], 'storage:' . $row['uuid']), true);
        } catch (\RuntimeException) {
            // Wrong app key (e.g. after reinstalling): show the storage as broken rather than failing every page.
            $settings = [];
        }

        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'driver' => (string) $row['driver'],
            'settings' => is_array($settings) ? array_map('strval', $settings) : [],
        ];
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, string> settings safe for the audit log
     */
    private static function redact(array $settings): array
    {
        unset($settings['key']);

        return $settings;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:/#', $path) === 1;
    }
}

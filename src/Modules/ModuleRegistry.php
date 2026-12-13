<?php

declare(strict_types=1);

namespace Kneppetelt\Modules;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Config;
use Kneppetelt\Core\Database;

/**
 * Which modules exist and which are switched on.
 * See docs/plan/02-architecture.md ("Module system").
 *
 * - A module listed in config `modules.disabled` is hard-off: admins cannot enable it.
 * - Otherwise the `module_settings` table decides; with no row, the module's
 *   default applies.
 *
 * Later phases add sharing, receiving and Entra modules here.
 */
final class ModuleRegistry
{
    /** @var array<string, array{kind: string, default: bool, required: bool}> */
    public const MODULES = [
        'auth.local' => ['kind' => 'auth', 'default' => true, 'required' => true],
        'mail.log' => ['kind' => 'mail', 'default' => true, 'required' => false],
        'mail.resend' => ['kind' => 'mail', 'default' => true, 'required' => false],
        'mail.sendgrid' => ['kind' => 'mail', 'default' => true, 'required' => false],
        'storage.local' => ['kind' => 'storage', 'default' => true, 'required' => false],
        'storage.azure_blob' => ['kind' => 'storage', 'default' => true, 'required' => false],
        'scan.clamav' => ['kind' => 'scanner', 'default' => true, 'required' => false],
        'feature.sharing' => ['kind' => 'feature', 'default' => true, 'required' => false],
        'feature.receiving' => ['kind' => 'feature', 'default' => true, 'required' => false],
    ];

    /** @var array<string, bool>|null */
    private ?array $stored = null;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly AuditLog $audit,
    ) {
    }

    public function exists(string $id): bool
    {
        return isset(self::MODULES[$id]);
    }

    public function isHardDisabled(string $id): bool
    {
        return in_array($id, (array) $this->config->get('modules.disabled', []), true);
    }

    public function isEnabled(string $id): bool
    {
        if (!$this->exists($id) || $this->isHardDisabled($id)) {
            return false;
        }
        if (self::MODULES[$id]['required']) {
            return true;
        }

        return $this->stored()[$id] ?? self::MODULES[$id]['default'];
    }

    /**
     * Mail driver names ("log", "resend", "sendgrid") whose module is enabled.
     *
     * @return list<string>
     */
    public function enabledMailDrivers(): array
    {
        $drivers = [];
        foreach (self::MODULES as $id => $module) {
            if ($module['kind'] === 'mail' && $this->isEnabled($id)) {
                $drivers[] = substr($id, strlen('mail.'));
            }
        }

        return $drivers;
    }

    /**
     * Switches a module on or off. Returns a lang key describing why it was
     * refused, or null on success.
     */
    public function setEnabled(string $id, bool $enabled, Actor $actor, ?string $currentMailDriver = null): ?string
    {
        if (!$this->exists($id)) {
            return 'modules.error.unknown';
        }
        if (self::MODULES[$id]['required'] && !$enabled) {
            return 'modules.error.required';
        }
        if ($enabled && $this->isHardDisabled($id)) {
            return 'modules.error.hard_disabled';
        }
        if (!$enabled && $id === 'mail.' . $currentMailDriver) {
            return 'modules.error.mail_in_use';
        }
        if ($this->isEnabled($id) === $enabled) {
            return null;
        }

        $this->db->execute(
            'INSERT INTO module_settings (module_id, enabled, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()',
            [$id, (int) $enabled, $actor->userId],
        );
        $this->stored = null;
        $this->audit->record($actor, $enabled ? 'module.enable' : 'module.disable', 'module', $id);

        return null;
    }

    /** @return array<string, bool> */
    private function stored(): array
    {
        if ($this->stored === null) {
            $this->stored = [];
            try {
                foreach ($this->db->fetchAll('SELECT module_id, enabled FROM module_settings') as $row) {
                    $this->stored[(string) $row['module_id']] = (bool) $row['enabled'];
                }
            } catch (\PDOException) {
                // Not migrated yet: defaults apply.
            }
        }

        return $this->stored;
    }
}

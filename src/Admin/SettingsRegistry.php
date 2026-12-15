<?php

declare(strict_types=1);

namespace Kneppetelt\Admin;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Core\IpRange;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Themes;
use Kneppetelt\Core\UserError;
use Kneppetelt\Modules\ModuleRegistry;

/**
 * The settings admins may change at runtime, with their types and limits.
 * Used by the admin settings page and `bin/kneppetelt settings`.
 *
 * Every setting here also has a default in config/defaults.php.
 */
final class SettingsRegistry
{
    public function __construct(
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly Themes $themes,
        private readonly ModuleRegistry $modules,
        private readonly ?ProviderService $providers = null,
    ) {
    }

    /**
     * Setting definitions, grouped for display. Types: string, email, int,
     * bool, choice, multi, secret.
     *
     * @return array<string, array<string, array{type: string, min?: int, max?: int, options?: list<string>}>>
     */
    public function groups(): array
    {
        $themeIds = array_keys($this->themes->available($this->allThemeIds()));

        return [
            'general' => [
                'branding.product_name' => ['type' => 'string', 'min' => 1, 'max' => 60],
                'layout.show_footer' => ['type' => 'bool'],
                'themes.available' => ['type' => 'multi', 'options' => $themeIds],
                'themes.default' => ['type' => 'choice', 'options' => ['auto', ...$themeIds]],
            ],
            'security' => [
                'mfa.guest.required' => ['type' => 'bool'],
                'auth.password_min_length' => ['type' => 'int', 'min' => 12, 'max' => 128],
                'auth.lockout_threshold' => ['type' => 'int', 'min' => 3, 'max' => 20],
                'auth.lockout_minutes' => ['type' => 'int', 'min' => 1, 'max' => 1440],
                'auth.mfa_remember_days' => ['type' => 'int', 'min' => 0, 'max' => 365],
                'session.idle_minutes_corp' => ['type' => 'int', 'min' => 5, 'max' => 480],
                'session.idle_minutes_guest' => ['type' => 'int', 'min' => 5, 'max' => 240],
                'session.absolute_hours' => ['type' => 'int', 'min' => 1, 'max' => 72],
                'auth.corp.allowed_providers' => ['type' => 'multi', 'options' => ['local', 'entra']],
                'auth.break_glass.min_length' => ['type' => 'int', 'min' => 16, 'max' => 128],
                'auth.break_glass.allowed_ips' => ['type' => 'string', 'min' => 0, 'max' => 2000],
            ],
            'sharing' => [
                'links.default_ttl_days' => ['type' => 'int', 'min' => 1, 'max' => 3650],
                'links.max_ttl_days' => ['type' => 'int', 'min' => 1, 'max' => 3650],
                'links.sensitive_default_ttl_days' => ['type' => 'int', 'min' => 1, 'max' => 365],
                'links.sensitive_max_ttl_days' => ['type' => 'int', 'min' => 1, 'max' => 365],
                'links.sensitive_max_downloads_per_recipient' => ['type' => 'int', 'min' => 1, 'max' => 1000],
                'links.store_retrievable_tokens' => ['type' => 'bool'],
                'uploads.identified_only' => ['type' => 'bool'],
            ],
            'email' => [
                'mail.driver' => ['type' => 'choice', 'options' => $this->modules->enabledMailDrivers()],
                'mail.from_email' => ['type' => 'email'],
                'mail.from_name' => ['type' => 'string', 'min' => 1, 'max' => 100],
                'mail.resend_api_key' => ['type' => 'secret'],
                'mail.sendgrid_api_key' => ['type' => 'secret'],
            ],
            'retention' => [
                'audit.retention_days' => ['type' => 'int', 'min' => 30, 'max' => 3650],
                'items.default_expiry_days' => ['type' => 'int', 'min' => 0, 'max' => 3650],
                'items.expiry_warning_days' => ['type' => 'int', 'min' => 1, 'max' => 60],
                'items.empty_inbox_folder_days' => ['type' => 'int', 'min' => 0, 'max' => 365],
                'items.trash_days' => ['type' => 'int', 'min' => 1, 'max' => 365],
                'links.access_log_days' => ['type' => 'int', 'min' => 30, 'max' => 3650],
            ],
        ];
    }

    /** @return array{type: string, min?: int, max?: int, options?: list<string>}|null */
    public function definition(string $key): ?array
    {
        foreach ($this->groups() as $settings) {
            if (isset($settings[$key])) {
                return $settings[$key];
            }
        }

        return null;
    }

    /** The current value for display. Secrets are never returned, only whether one is set. */
    public function displayValue(string $key): mixed
    {
        $definition = $this->definition($key);
        if (($definition['type'] ?? '') === 'secret') {
            $value = $this->settings->get($key, '');

            return is_string($value) && $value !== '';
        }

        return $this->settings->get($key);
    }

    /** "stored" (set here, in the UI or CLI), "local" (config/local.php) or "default". */
    public function source(string $key): string
    {
        return $this->settings->source($key);
    }

    /**
     * Forgets the value set in the UI or CLI, so config/local.php or the default
     * applies again. Returns a lang key describing a problem, or null.
     */
    public function reset(string $key, Actor $actor): ?string
    {
        if ($this->definition($key) === null) {
            return 'settings.error.unknown';
        }
        if (!$this->settings->isStored($key)) {
            return null;
        }
        $definition = $this->definition($key);
        $old = $this->displayValue($key);
        $this->settings->reset($key);
        $passwordsOff = !in_array('local', (array) $this->settings->get($key), true);
        $ssoReady = $this->providers !== null && $this->providers->enabled() !== [];
        if ($key === 'auth.corp.allowed_providers' && $passwordsOff && !$ssoReady) {
            // The file value would lock out password sign-in with no working single sign-on.
            $this->settings->set($key, $old, $actor->userId);

            return 'settings.error.need_sso_provider';
        }
        $this->audit->record($actor, 'settings.reset', 'setting', $key, ['secret' => $definition['type'] === 'secret']);

        return null;
    }

    /**
     * Validates and stores one setting. Returns a lang key describing the
     * problem, or null on success. An empty secret means "keep the current one".
     */
    public function update(string $key, mixed $raw, Actor $actor): ?string
    {
        $definition = $this->definition($key);
        if ($definition === null) {
            return 'settings.error.unknown';
        }

        $type = $definition['type'];
        if ($type === 'secret') {
            $raw = is_string($raw) ? trim($raw) : '';
            if ($raw === '') {
                return null;
            }
            $this->settings->setSecret($key, $raw, $actor->userId);
            $this->audit->record($actor, 'settings.update', 'setting', $key, ['secret' => true]);

            return null;
        }

        [$value, $error] = self::coerce($type, $raw, $definition);
        if ($error !== null) {
            return $error;
        }
        if ($key === 'themes.available' && $value === []) {
            return 'settings.error.need_theme';
        }
        if ($key === 'auth.corp.allowed_providers') {
            if ($value === []) {
                return 'settings.error.need_provider';
            }
            // Never block passwords before single sign-on works.
            if (!in_array('local', (array) $value, true) && ($this->providers === null || $this->providers->enabled() === [])) {
                return 'settings.error.need_sso_provider';
            }
        }
        if ($key === 'auth.break_glass.allowed_ips') {
            try {
                IpRange::parseList((string) $value);
            } catch (UserError $e) {
                return $e->key;
            }
        }

        $old = $this->settings->get($key);
        if ($old === $value) {
            return null;
        }
        $this->settings->set($key, $value, $actor->userId);
        $this->audit->record($actor, 'settings.update', 'setting', $key, ['from' => $old, 'to' => $value]);

        return null;
    }

    /**
     * @param array{type: string, min?: int, max?: int, options?: list<string>} $definition
     * @return array{0: mixed, 1: ?string}
     */
    private static function coerce(string $type, mixed $raw, array $definition): array
    {
        switch ($type) {
            case 'bool':
                return [in_array($raw, [true, 1, '1', 'on', 'true', 'yes'], true), null];
            case 'int':
                if (!is_scalar($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
                    return [null, 'settings.error.int'];
                }
                $int = (int) $raw;
                if ($int < ($definition['min'] ?? PHP_INT_MIN) || $int > ($definition['max'] ?? PHP_INT_MAX)) {
                    return [null, 'settings.error.range'];
                }

                return [$int, null];
            case 'email':
                $email = is_string($raw) ? trim($raw) : '';

                return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? [null, 'settings.error.email'] : [$email, null];
            case 'choice':
                return in_array($raw, $definition['options'] ?? [], true) ? [$raw, null] : [null, 'settings.error.choice'];
            case 'multi':
                $values = is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
                foreach ($values as $value) {
                    if (!in_array($value, $definition['options'] ?? [], true)) {
                        return [null, 'settings.error.choice'];
                    }
                }

                return [array_values(array_unique($values)), null];
            default:
                $text = is_string($raw) ? trim($raw) : '';
                $length = mb_strlen($text);
                if ($length < ($definition['min'] ?? 0) || $length > ($definition['max'] ?? 1000)) {
                    return [null, 'settings.error.length'];
                }

                return [$text, null];
        }
    }

    /** @return list<string> */
    private function allThemeIds(): array
    {
        $ids = [];
        foreach (glob(dirname(__DIR__, 2) . '/themes/*/theme.css') ?: [] as $file) {
            $ids[] = basename(dirname($file));
        }
        sort($ids);

        return $ids;
    }
}

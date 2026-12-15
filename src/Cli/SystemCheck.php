<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

use Kneppetelt\Core\Config;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Maintenance;
use Kneppetelt\Core\Migrator;
use Kneppetelt\Core\Version;

/**
 * Installation health checks, used by `check`, `install` and `upgrade`.
 *
 * Each check returns a result with status ok, warn or fail. Any fail means the
 * installation is not safe or not working.
 */
final class SystemCheck
{
    public const MIN_PHP = '8.4.0';

    /** PHP extensions the application needs. */
    public const EXTENSIONS = ['pdo_mysql', 'sodium', 'curl', 'mbstring', 'intl', 'fileinfo'];

    /** Folders that must never be served; each carries a deny-all .htaccess. */
    public const PROTECTED_DIRS = ['src', 'config', 'templates', 'migrations', 'bin', 'var', 'lang', 'docs', 'tests', 'tools', 'vendor', '.github'];

    /**
     * Paths that must NOT be downloadable over HTTP. Requested during the
     * web exposure test; any 200 response is a failure.
     */
    public const SENSITIVE_PATHS = [
        'README.md',
        'INSTALL.md',
        'CHANGELOG.md',
        'CLAUDE.md',
        'SECURITY.md',
        'LICENSE',
        'composer.json',
        '.htaccess',
        '.git/HEAD',
        '.git/config',
        '.github/workflows/ci.yml',
        'config/local.php',
        'config/defaults.php',
        'config/local.php.example',
        'src/bootstrap.php',
        'src/Core/App.php',
        'migrations/0001_settings.sql',
        'templates/layout.php',
        'bin/kneppetelt',
        'var/log/app.log',
        'var/maintenance.json',
        'themes/light/manifest.json',
        'lang/en.php',
    ];

    /** @var list<array{check: string, status: string, message: string}> */
    private array $results = [];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Requirements that do not need configuration: PHP, extensions, folders.
     *
     * @return list<array{check: string, status: string, message: string}>
     */
    public function requirements(): array
    {
        $this->results = [];

        $this->add('Kneppetelt version', 'ok', Version::NUMBER);
        $this->add(
            'PHP version',
            version_compare(PHP_VERSION, self::MIN_PHP, '>=') ? 'ok' : 'fail',
            PHP_VERSION . ' (need ' . self::MIN_PHP . ' or newer)',
        );

        $this->result('Password hashing (Argon2id)', defined('PASSWORD_ARGON2ID'), 'available', 'PHP was built without Argon2id support');

        foreach (self::EXTENSIONS as $extension) {
            $this->result("PHP extension {$extension}", extension_loaded($extension), 'loaded', 'missing');
        }

        foreach (['var', 'var/log', 'var/cache', 'var/tmp'] as $dir) {
            $path = "{$this->root}/{$dir}";
            $problem = is_dir($path) ? 'not writable by ' . $this->currentUser() : 'missing';
            $this->result("Writable {$dir}/", is_dir($path) && is_writable($path), 'writable', $problem);
        }

        $missing = [];
        foreach (self::PROTECTED_DIRS as $dir) {
            if (is_dir("{$this->root}/{$dir}") && !is_file("{$this->root}/{$dir}/.htaccess")) {
                $missing[] = "{$dir}/";
            }
        }
        $this->result('Deny files in protected folders', $missing === [], 'present', 'missing .htaccess in ' . implode(', ', $missing));
        $this->result('Root .htaccess', is_file("{$this->root}/.htaccess"), 'present', 'missing');

        return $this->results;
    }

    /**
     * Every check: requirements, configuration, database, and optionally the
     * HTTP exposure test against app.base_url.
     *
     * @return list<array{check: string, status: string, message: string}>
     */
    public function all(Config $config, bool $http = true, bool $verifyTls = true): array
    {
        $results = $this->requirements();
        $this->results = $results;

        if (!$config->isInstalled()) {
            $this->add('Configuration', 'fail', 'config/local.php not found: run `bin/kneppetelt install`');

            return $this->results;
        }
        $this->checkConfig($config);
        $this->checkDatabase($config);

        if (Maintenance::forRoot($this->root)->isOn()) {
            $this->add('Maintenance mode', 'warn', 'ON: the site answers 503. Turn off with `bin/kneppetelt maintenance off`');
        }

        if ($http) {
            $this->checkHttp((string) $config->get('app.base_url', ''), $verifyTls);
        }

        return $this->results;
    }

    /**
     * Time: the app stores and compares everything in UTC, so time zones do not
     * matter, but clocks do (sign-in codes are time-based, links expire).
     */
    private function checkClock(Database $db): void
    {
        $dbTime = (int) $db->fetchValue('SELECT UNIX_TIMESTAMP()');
        $drift = abs($dbTime - time());
        $this->result('Clock: PHP and MariaDB agree', $drift <= 2, 'within 2 seconds', "{$drift} seconds apart", 'warn');

        if (PHP_OS_FAMILY === 'Linux' && is_dir('/run/systemd')) {
            $synced = self::clockSynchronized();
            if ($synced === null) {
                $this->add(
                    'Clock: synchronized (NTP)',
                    'warn',
                    'could not be checked from PHP: confirm "System clock synchronized: yes" in `timedatectl status`',
                );
            } else {
                $this->result(
                    'Clock: synchronized (NTP)',
                    $synced,
                    'yes',
                    'no: check `timedatectl status` and the time service (authenticator codes need an accurate clock)',
                    'warn',
                );
            }
        }

        $zones = $db->fetchOne('SELECT @@global.time_zone AS global_zone, @@system_time_zone AS system_zone');
        $os = is_link('/etc/localtime') ? preg_replace('#^.*/zoneinfo/#', '', (string) readlink('/etc/localtime')) : date_default_timezone_get();
        $this->add('Time zones', 'ok', sprintf(
            'app: UTC (always); MariaDB connection: UTC (set per connection; server default %s/%s); PHP ini: %s; OS: %s',
            (string) ($zones['global_zone'] ?? '?'),
            (string) ($zones['system_zone'] ?? '?'),
            ini_get('date.timezone') ?: 'not set',
            $os,
        ));
    }

    /** @param list<array{check: string, status: string, message: string}> $results */
    public static function hasFailures(array $results): bool
    {
        foreach ($results as $result) {
            if ($result['status'] === 'fail') {
                return true;
            }
        }

        return false;
    }

    private function checkConfig(Config $config): void
    {
        $path = (string) $config->localPath();
        $this->add('Configuration file', 'ok', $path);

        if (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0o004) !== 0) {
            $this->add('Configuration file permissions', 'warn', 'readable by all users; run `chmod 640` on it');
        }

        foreach (['app.key' => 'App key', 'app.pepper' => 'Token pepper'] as $key => $label) {
            $raw = base64_decode((string) $config->get($key, ''), true);
            $this->result($label, $raw !== false && strlen($raw) === 32, '256-bit', "{$key} must be 32 random bytes, base64-encoded");
        }

        $baseUrl = (string) $config->get('app.base_url', '');
        if ($baseUrl === '' || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            $this->add('Base URL', 'fail', 'app.base_url is not a valid URL');
        } else {
            $https = str_starts_with($baseUrl, 'https://');
            $this->result('Base URL', $https, $baseUrl, "{$baseUrl} (not HTTPS: only acceptable for local testing)", 'warn');
        }

        if ($config->get('app.debug') === true) {
            $this->add('Debug mode', 'warn', 'app.debug is on: error details are shown to visitors');
        }
    }

    private function checkDatabase(Config $config): void
    {
        try {
            $db = Database::fromConfig($config);
            $version = (string) $db->fetchValue('SELECT VERSION()');
            $this->add('Database connection', 'ok', $version);
            if (stripos($version, 'mariadb') === false) {
                $this->add('Database server', 'warn', 'not MariaDB: only MariaDB is supported');
            }
        } catch (\Throwable $e) {
            $this->add('Database connection', 'fail', $e->getMessage());

            return;
        }

        $this->checkClock($db);

        $migrator = new Migrator($db, $this->root . '/migrations');
        foreach ($migrator->verify() as $problem) {
            $this->add('Migrations', 'fail', $problem);
        }
        $pending = count($migrator->pending());
        $this->add('Migrations', $pending === 0 ? 'ok' : 'fail', $pending === 0 ? 'up to date' : "{$pending} pending: run `bin/kneppetelt migrate`");
        if ($pending > 0) {
            return;
        }

        $settings = new \Kneppetelt\Core\Settings($config, $db);
        $driver = (string) $settings->get('mail.driver', 'log');
        $this->result('Email', $driver !== 'log', "sent with {$driver}", "driver is 'log': emails are written to var/log/mail.log, not sent", 'warn');

        $lastCron = $db->fetchValue("SELECT UNIX_TIMESTAMP(last_finished_at) FROM cron_state WHERE task = 'mail.send'");
        $this->result(
            'Cron',
            $lastCron !== null && time() - (int) $lastCron < 600,
            'running',
            $lastCron === null ? 'has never run: add the crontab line (see `bin/kneppetelt help cron`)' : 'has not run for over 10 minutes',
            'warn',
        );

        $admins = (int) $db->fetchValue("SELECT COUNT(*) FROM users WHERE user_type = 'admin' AND status = 'active'");
        $this->result(
            'Administrators',
            $admins > 0,
            "{$admins} active",
            'none active: create one with `bin/kneppetelt user:create --type=admin --totp`',
            'warn',
        );

        $modules = new \Kneppetelt\Modules\ModuleRegistry($db, $config, new \Kneppetelt\Audit\AuditLog($db));
        if ($modules->isEnabled('scan.clamav')) {
            $scanner = new \Kneppetelt\Scanning\ClamavScanner((string) $settings->get('scan.socket', 'unix:///var/run/clamav/clamd.ctl'), 10);
            try {
                $this->add('Virus scanner (clamd)', 'ok', $scanner->version());
            } catch (\Kneppetelt\Scanning\ScanException $e) {
                $this->add('Virus scanner (clamd)', 'fail', $e->getMessage() . ': uploads stay "pending" and cannot be downloaded');
            }
        } else {
            $this->add('Virus scanner (clamd)', 'warn', 'switched off under Modules: new files are not scanned');
        }

        try {
            $crypto = \Kneppetelt\Core\Crypto::fromConfig($config);
            $storages = new \Kneppetelt\Storage\StorageService(
                $db,
                $crypto,
                new \Kneppetelt\Core\HttpClient(),
                $modules,
                new \Kneppetelt\Audit\AuditLog($db),
                $this->root,
            );
            foreach ($storages->all() as $storage) {
                $problem = $storages->test($storage['id']);
                $this->result("Storage \"{$storage['name']}\"", $problem === null, 'reachable and writable', (string) $problem);
            }
        } catch (\RuntimeException $e) {
            $this->add('Storage', 'fail', $e->getMessage());
        }

        $sso = (int) $db->fetchValue('SELECT COUNT(*) FROM auth_providers WHERE enabled = 1');
        if ($sso > 0) {
            // Entra sign-in needs the tenant's signing keys from Microsoft.
            try {
                $keys = 'https://login.microsoftonline.com/common/discovery/v2.0/keys';
                $response = (new \Kneppetelt\Core\HttpClient())->request('GET', $keys, [], null, 10);
                $ok = $response['status'] === 200;
                $this->result('Entra ID reachable', $ok, 'login.microsoftonline.com answers', "HTTP {$response['status']}", 'warn');
            } catch (\RuntimeException $e) {
                $this->add('Entra ID reachable', 'warn', 'cannot reach login.microsoftonline.com: ' . $e->getMessage());
            }
        }
        if ($sso > 0) {
            try {
                $providers = new \Kneppetelt\Auth\Sso\ProviderService(
                    $db,
                    \Kneppetelt\Core\Crypto::fromConfig($config),
                    new \Kneppetelt\Groups\GroupRepository($db),
                    new \Kneppetelt\Audit\AuditLog($db),
                );
                foreach ($providers->expiringCertificates(30) as $cert) {
                    $this->add("Entra certificate \"{$cert['provider']}\"", $cert['days'] < 0 ? 'fail' : 'warn', $cert['days'] < 0
                        ? "expired on {$cert['expires']} UTC: sign-in with Entra fails. Create a new one under Administration → Sign-in"
                        : "expires in {$cert['days']} days ({$cert['expires']} UTC): renew it under Administration → Sign-in");
                }
            } catch (\RuntimeException) {
                // Unreadable settings are reported by the storage and settings checks.
            }
        }
        $breakGlass = (int) $db->fetchValue("SELECT COUNT(*) FROM users WHERE break_glass = 1 AND status = 'active'");
        $local = json_decode((string) $db->fetchValue("SELECT value FROM settings WHERE name = 'auth.corp.allowed_providers'"), true);
        if (is_array($local) && !in_array('local', $local, true)) {
            $this->result(
                'Break-glass accounts',
                $breakGlass > 0,
                "{$breakGlass} active",
                'none: passwords are off for staff, so an Entra outage would lock everyone out. An ordinary admin with a password '
                    . 'does not count. Create one with: user:create --break-glass --totp (see docs/entra-id-setup.md, step 8)',
                'warn',
            );
        }

        $audit = (new \Kneppetelt\Audit\AuditLog($db))->verify();
        $this->result('Audit log integrity', $audit['ok'], "{$audit['rows']} records intact", (string) $audit['problem']);
    }

    /**
     * Is the system clock synchronized? true or false, or null when it cannot be told.
     *
     * systemd-timesyncd leaves a marker file. Other time services (chrony, ntpd,
     * a cloud provider's agent) do not, so ask timedatectl, which reports the
     * kernel's own "synchronized" state whichever service keeps the time.
     */
    private static function clockSynchronized(): ?bool
    {
        if (is_file('/run/systemd/timesync/synchronized')) {
            return true;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('exec') || in_array('exec', $disabled, true)) {
            return null;
        }
        $lines = [];
        $code = 1;
        @exec('timedatectl show --property=NTPSynchronized --value 2>/dev/null', $lines, $code);
        $answer = strtolower(trim($lines[0] ?? ''));

        return $code === 0 && in_array($answer, ['yes', 'no'], true) ? $answer === 'yes' : null;
    }

    private function checkHttp(string $baseUrl, bool $verifyTls): void
    {
        if ($baseUrl === '' || !extension_loaded('curl')) {
            $this->add('Web exposure test', 'warn', 'skipped (needs app.base_url and the curl extension)');

            return;
        }

        // The front page redirects to /login (303), so test the sign-in page itself.
        $home = $this->fetch($baseUrl . '/login', $verifyTls);
        if ($home['error'] !== null) {
            $this->add('Web exposure test', 'warn', "cannot reach {$baseUrl}/ from this server ({$home['error']}). "
                . 'Run the test from another machine, or use --skip-http');

            return;
        }

        // 503 = maintenance mode or not installed yet; headers must be present either way.
        $homeOk = in_array($home['status'], [200, 503], true);
        $this->add('Sign-in page', $homeOk ? 'ok' : 'fail', "/login: HTTP {$home['status']}");
        $this->add(
            'Security headers',
            isset($home['headers']['content-security-policy'], $home['headers']['x-content-type-options']) ? 'ok' : 'fail',
            isset($home['headers']['content-security-policy']) ? 'present' : 'Content-Security-Policy missing: is index.php handling requests?',
        );

        $css = $this->fetch($baseUrl . '/assets/css/base.css', $verifyTls);
        $this->add('Static assets', $css['status'] === 200 ? 'ok' : 'fail', "assets/css/base.css: HTTP {$css['status']}");

        $exposed = [];
        foreach (self::SENSITIVE_PATHS as $path) {
            $result = $this->fetch($baseUrl . '/' . $path, $verifyTls);
            if ($result['status'] === 200) {
                $exposed[] = $path;
            }
        }
        $this->add(
            'Web exposure test',
            $exposed === [] ? 'ok' : 'fail',
            $exposed === []
                ? count(self::SENSITIVE_PATHS) . ' sensitive paths all blocked'
                : 'DOWNLOADABLE: ' . implode(', ', $exposed) . '. Check AllowOverride All and mod_rewrite',
        );
    }

    /** @return array{status: int, headers: array<string, string>, error: string|null} */
    private function fetch(string $url, bool $verifyTls): array
    {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
            CURLOPT_USERAGENT => 'kneppetelt-check',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $ok === false ? curl_error($ch) : null;

        return ['status' => $status, 'headers' => $headers, 'error' => $error];
    }

    /** Adds an ok result with $okMessage, or a $failStatus result with $failMessage. */
    private function result(string $check, bool $ok, string $okMessage, string $failMessage, string $failStatus = 'fail'): void
    {
        $this->add($check, $ok ? 'ok' : $failStatus, $ok ? $okMessage : $failMessage);
    }

    private function add(string $check, string $status, string $message): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'message' => $message];
    }

    private function currentUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info)) {
                return (string) $info['name'];
            }
        }

        return get_current_user();
    }
}

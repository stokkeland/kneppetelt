<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Cli\SystemCheck;
use Kneppetelt\Core\Config;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Maintenance;
use Kneppetelt\Core\Migrator;

final class UpgradeCommand implements Command
{
    public function __construct(private readonly string $root)
    {
    }

    public function name(): string
    {
        return 'upgrade';
    }

    public function description(): string
    {
        return 'Finish an upgrade after `git pull`: migrate the database and run checks';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt upgrade [--backup] [--skip-http] [--insecure]

            Run after `git pull`. Turns maintenance mode on, optionally backs up the
            database, checks the bundled libraries in vendor/, applies pending
            migrations, clears caches, turns maintenance mode off, and runs `check`.
            If a step fails, maintenance mode stays on so you can fix the problem.

            Options:
              --backup      Dump the database (mariadb-dump) to var/backups/ first
              --skip-http   Skip the web exposure test at the end
              --insecure    Do not verify TLS during the web exposure test
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $config = Config::load($this->root);
        if (!$config->isInstalled()) {
            $output->error('Not installed: run `bin/kneppetelt install` first.');

            return 1;
        }

        $maintenance = Maintenance::forRoot($this->root);
        // Left on afterwards only if an admin turned it on by hand. A flag left
        // by an earlier, failed upgrade is cleared once this upgrade succeeds.
        $wasOn = $maintenance->isOn() && ($maintenance->info()['reason'] ?? '') !== 'upgrade';
        $maintenance->enable('upgrade');
        $output->status('ok', 'Maintenance mode', 'on');

        if ($input->flag('backup')) {
            $file = $this->backup($config);
            $output->status('ok', 'Database backup', $file);
        }

        $problems = $this->verifyVendor();
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $output->status('fail', 'Bundled libraries', $problem);
            }
            $output->error('Upgrade stopped; maintenance mode is still on. Make sure `git pull` completed cleanly.');

            return 1;
        }
        $output->status('ok', 'Bundled libraries', 'match composer.lock');

        $migrator = new Migrator(Database::fromConfig($config), $this->root . '/migrations');
        $done = $migrator->migrate(static fn (string $version) => $output->line("Applying {$version} ..."));
        $output->status('ok', 'Migrations', count($done) . ' applied');

        $this->clearCache();
        $output->status('ok', 'Cache', 'cleared');

        if (!$wasOn) {
            $maintenance->disable();
            $output->status('ok', 'Maintenance mode', 'off');
        } else {
            $output->status('warn', 'Maintenance mode', 'left on, because it was on before the upgrade');
        }

        $output->line();
        $output->info('Running checks');
        $results = (new SystemCheck($this->root))->all(Config::load($this->root), !$input->flag('skip-http'), !$input->flag('insecure'));
        CheckCommand::print($results, false, $output);

        return SystemCheck::hasFailures($results) ? 1 : 0;
    }

    /**
     * Confirms that vendor/ (committed to git) matches composer.lock, so a
     * partial pull cannot leave mismatched libraries in place.
     *
     * @return list<string>
     */
    private function verifyVendor(): array
    {
        $lockFile = $this->root . '/composer.lock';
        if (!is_file($lockFile)) {
            return []; // No third-party libraries yet.
        }

        $lock = json_decode((string) file_get_contents($lockFile), true);
        $installedFile = $this->root . '/vendor/composer/installed.json';
        $installed = is_file($installedFile) ? json_decode((string) file_get_contents($installedFile), true) : null;
        if (!is_array($lock) || !is_array($installed)) {
            return ['composer.lock or vendor/composer/installed.json is missing or unreadable'];
        }

        $versions = [];
        foreach ($installed['packages'] ?? $installed as $package) {
            if (is_array($package) && isset($package['name'], $package['version'])) {
                $versions[$package['name']] = $package['version'];
            }
        }

        $problems = [];
        foreach ($lock['packages'] ?? [] as $package) {
            $name = (string) ($package['name'] ?? '');
            if (($versions[$name] ?? null) !== ($package['version'] ?? null)) {
                $problems[] = "{$name}: composer.lock wants " . ($package['version'] ?? '?') . ', vendor/ has ' . ($versions[$name] ?? 'nothing');
            }
        }

        return $problems;
    }

    private function clearCache(): void
    {
        $dir = $this->root . '/var/cache';
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->getFilename() === '.gitkeep') {
                continue;
            }
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }

    /**
     * The dump tool: mariadb-dump on current MariaDB, mysqldump on older systems,
     * where newer packages may no longer provide the old name.
     */
    private static function dumpTool(): string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            foreach (['mariadb-dump', 'mysqldump'] as $tool) {
                if ($dir !== '' && is_executable($dir . DIRECTORY_SEPARATOR . $tool)) {
                    return $tool;
                }
            }
        }

        return 'mariadb-dump';
    }

    /** Dumps the database. The password goes in a temporary file, never on the command line. */
    private function backup(Config $config): string
    {
        $dir = $this->root . '/var/backups';
        if (!is_dir($dir) && !mkdir($dir, 0o750, true)) {
            throw new \RuntimeException("Cannot create {$dir}");
        }

        $credentials = $this->root . '/var/tmp/mysqldump-' . bin2hex(random_bytes(8)) . '.cnf';
        $lines = ['[client]', 'user=' . $config->get('db.user'), 'password="' . addcslashes((string) $config->get('db.password'), '"\\') . '"'];
        if ((string) $config->get('db.socket', '') !== '') {
            $lines[] = 'socket=' . $config->get('db.socket');
        } else {
            $lines[] = 'host=' . $config->get('db.host');
            $lines[] = 'port=' . (int) $config->get('db.port');
        }
        $old = umask(0o077);
        file_put_contents($credentials, implode("\n", $lines) . "\n");
        umask($old);

        $file = $dir . '/kneppetelt-' . gmdate('Ymd-His') . '.sql';
        try {
            try {
                $process = proc_open(
                    [
                        self::dumpTool(),
                        '--defaults-extra-file=' . $credentials,
                        '--single-transaction',
                        '--routines',
                        '--triggers',
                        (string) $config->get('db.name'),
                    ],
                    [1 => ['file', $file, 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
            } catch (\ErrorException) {
                $process = false; // Not found: the error handler turns PHP's warning into an exception.
            }
            if (!is_resource($process)) {
                @unlink($file);
                throw new \RuntimeException(
                    'Cannot start the database dump tool (mariadb-dump). Install the package mariadb-client, then run this again. '
                    . 'Nothing was changed, but maintenance mode is still on.',
                );
            }
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                @unlink($file);
                throw new \RuntimeException('Database dump failed: ' . trim((string) $errors));
            }
        } finally {
            @unlink($credentials);
        }
        @chmod($file, 0o640);

        return $file;
    }
}

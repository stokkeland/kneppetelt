<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\ConfigWriter;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Cli\SystemCheck;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Config;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Migrator;

final class InstallCommand implements Command
{
    public function __construct(private readonly string $root)
    {
    }

    public function name(): string
    {
        return 'install';
    }

    public function description(): string
    {
        return 'First-time setup: write config/local.php and create the database tables';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt install [options]

            Checks requirements, asks for the site URL and database details, tests
            the database connection, writes config/local.php with a newly generated
            app key and token pepper, creates the database tables, and runs `check`.
            Values not given as options are asked for interactively.

            The database and its user must already exist, for example:
              CREATE DATABASE kneppetelt CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
              CREATE USER 'kneppetelt'@'localhost' IDENTIFIED BY '...';
              GRANT ALL PRIVILEGES ON kneppetelt.* TO 'kneppetelt'@'localhost';

            Options:
              --base-url=URL        Public URL, e.g. https://files.example.com or
                                    https://example.com/files
              --db-host=HOST        Default: localhost
              --db-port=PORT        Default: 3306
              --db-socket=PATH      Unix socket (instead of host and port)
              --db-name=NAME        Default: kneppetelt
              --db-user=USER        Default: kneppetelt
              --db-password=PASS    Prefer the prompt: options show up in shell history
              --skip-http           Skip the web exposure test at the end
              --insecure            Do not verify TLS during the web exposure test
              --admin-email=EMAIL   First administrator's email address
              --admin-name=NAME     First administrator's name
              --skip-admin          Do not create an administrator now
              --ignore-requirements Continue even if PHP requirements fail (testing only)
              --force               Overwrite an existing config/local.php (generates
                                    NEW keys: existing encrypted secrets become unreadable)
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        // Same rule as Config::load(): KNEPPETELT_CONFIG, if set, names the file.
        $env = getenv('KNEPPETELT_CONFIG');
        $configPath = is_string($env) && $env !== '' ? $env : $this->root . '/config/local.php';
        if (is_file($configPath) && !$input->flag('force')) {
            $output->error('Already installed (config/local.php exists). To upgrade, run `bin/kneppetelt upgrade`.');

            return 1;
        }

        $output->info('Checking requirements');
        $requirements = (new SystemCheck($this->root))->requirements();
        CheckCommand::print($requirements, false, $output);
        if (SystemCheck::hasFailures($requirements) && !$input->flag('ignore-requirements')) {
            $output->error('Fix the failed requirements above, then run install again.');

            return 1;
        }

        $output->line();
        $output->info('Site');
        $baseUrl = rtrim($input->option('base-url') ?? $output->ask('Public URL of this site (e.g. https://files.example.com)'), '/');
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#', $baseUrl)) {
            $output->error("Not a valid http(s) URL: '{$baseUrl}'");

            return 1;
        }
        if (!str_starts_with($baseUrl, 'https://')) {
            $output->warn('The URL is not HTTPS. Use HTTPS for anything other than local testing.');
        }

        $output->line();
        $output->info('Database (MariaDB)');
        $db = [
            'socket' => $input->option('db-socket') ?? '',
            'host' => $input->option('db-host') ?? 'localhost',
            'port' => (int) ($input->option('db-port') ?? 3306),
            'name' => $input->option('db-name') ?? 'kneppetelt',
            'user' => $input->option('db-user') ?? 'kneppetelt',
            'password' => $input->option('db-password') ?? '',
        ];
        if ($db['socket'] === '') {
            $db['host'] = $input->hasOption('db-host') ? $db['host'] : $output->ask('Host', $db['host']);
            $db['port'] = $input->hasOption('db-port') ? $db['port'] : (int) $output->ask('Port', (string) $db['port']);
        }
        $db['name'] = $input->hasOption('db-name') ? $db['name'] : $output->ask('Database name', $db['name']);
        $db['user'] = $input->hasOption('db-user') ? $db['user'] : $output->ask('Database user', $db['user']);
        $db['password'] = $input->hasOption('db-password') ? $db['password'] : $output->ask('Database password', '', true);

        try {
            $version = (string) (new Database($db))->fetchValue('SELECT VERSION()');
            $output->status('ok', 'Database connection', $version);
        } catch (\Throwable $e) {
            $output->status('fail', 'Database connection', $e->getMessage());
            $output->error('Nothing was written. Check the database details and try again.');

            return 1;
        }

        $values = [
            'app' => [
                'base_url' => $baseUrl,
                'key' => base64_encode(random_bytes(32)),
                'pepper' => base64_encode(random_bytes(32)),
            ],
            'db' => $db['socket'] !== ''
                ? ['socket' => $db['socket'], 'name' => $db['name'], 'user' => $db['user'], 'password' => $db['password']]
                : ['host' => $db['host'], 'port' => $db['port'], 'name' => $db['name'], 'user' => $db['user'], 'password' => $db['password']],
        ];
        ConfigWriter::write($configPath, $values);
        $output->status('ok', 'Configuration written', $configPath . ' (back it up: it holds the encryption key)');

        $config = Config::load($this->root);
        $migrator = new Migrator(Database::fromConfig($config), $this->root . '/migrations');
        $done = $migrator->migrate(static fn (string $version) => $output->line("Applying {$version} ..."));
        $output->status('ok', 'Database tables', count($done) . ' migration(s) applied');

        if (!$input->flag('skip-admin')) {
            $output->line();
            $output->info('First administrator');
            if ($this->createFirstAdmin($input, $output) !== 0) {
                $output->error('No administrator was created. Create one later with `bin/kneppetelt user:create --type=admin --totp`.');
            }
        }

        $output->line();
        $output->info('Running checks');
        $results = (new SystemCheck($this->root))->all($config, !$input->flag('skip-http'), !$input->flag('insecure'));
        CheckCommand::print($results, false, $output);

        $output->line();
        $output->success('Installation finished.');
        $output->line('Next steps:');
        $output->line('  1. Add the maintenance job to cron (e.g. in /etc/cron.d/kneppetelt):');
        $output->line('       * * * * * www-data php ' . $this->root . '/bin/kneppetelt cron');
        $output->line('  2. Sign in at ' . $baseUrl . '/ and set up email under Administration > Settings.');
        $output->line('     Until then emails are written to var/log/mail.log instead of being sent.');

        return SystemCheck::hasFailures($results) ? 1 : 0;
    }

    /**
     * Creates the first admin. In a terminal: with a password and an
     * authenticator app set up on the spot (email is not configured yet, so
     * emailed codes would land in var/log/mail.log). Without a terminal: an
     * invitation, whose link is in var/log/mail.log until email is set up.
     */
    private function createFirstAdmin(Input $input, Output $output): int
    {
        $options = ['type' => 'admin'];
        if ($input->option('admin-email') !== null) {
            $options['email'] = (string) $input->option('admin-email');
        }
        if ($input->option('admin-name') !== null) {
            $options['name'] = (string) $input->option('admin-name');
        }
        $options[$output->isInteractive() ? 'totp' : 'invite'] = true;

        $app = null;
        $users = new UserCommand(function () use (&$app): App {
            return $app ??= App::create($this->root);
        });

        try {
            $result = $users->run(new Input('user', ['create'], $options), $output);
            if ($result === 0 && isset($options['invite']) && $app instanceof App) {
                // Send the invitation now rather than waiting for cron.
                $app->services->get(\Kneppetelt\Mail\Mailer::class)->processQueue();
                if ((string) $app->settings->get('mail.driver', 'log') === 'log') {
                    $output->warn('Email is not set up yet: the invitation link is in var/log/mail.log.');
                }
            }

            return $result;
        } catch (\Kneppetelt\Core\UserError $e) {
            $output->error(\Kneppetelt\Core\Translator::load($this->root . '/lang', 'en')->get($e->key, $e->params));

            return 1;
        }
    }
}

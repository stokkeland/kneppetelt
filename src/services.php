<?php

/**
 * Service wiring. Each factory runs once, on first use.
 *
 * Services that need the database only work once the app is installed.
 */

declare(strict_types=1);

use Kneppetelt\Admin\SettingsRegistry;
use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Authenticator;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Auth\PasswordTokens;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Container;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\HttpClient;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Cron\Scheduler;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Modules\ModuleRegistry;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

return static function (Container $c, App $app): void {
    $db = static fn (): Database => $app->db ?? throw new \RuntimeException('Not installed: no database configured.');
    $crypto = static fn (): Crypto => $app->crypto ?? throw new \RuntimeException('app.key and app.pepper must be set.');

    $c->set(HttpClient::class, static fn () => new HttpClient());
    $c->set(AuditLog::class, static fn () => new AuditLog($db()));
    $c->set(RateLimiter::class, static fn () => new RateLimiter($db(), $crypto()));
    $c->set(UserRepository::class, static fn () => new UserRepository($db()));
    $c->set(Passwords::class, static fn () => new Passwords(max(12, (int) $app->settings->get('auth.password_min_length', 12))));
    $c->set(PasswordTokens::class, static fn (Container $c) => new PasswordTokens($db(), $crypto(), $c->get(UserRepository::class)));
    $c->set(ModuleRegistry::class, static fn (Container $c) => new ModuleRegistry($db(), $app->config, $c->get(AuditLog::class)));

    $c->set(SessionManager::class, static fn () => new SessionManager(
        $db(),
        $crypto(),
        $app->settings,
        $app->url,
        str_starts_with((string) $app->config->get('app.base_url', ''), 'https://'),
    ));

    $c->set(Mailer::class, static fn (Container $c) => new Mailer(
        $db(),
        $app->settings,
        $app->view,
        $app->translator,
        $c->get(ModuleRegistry::class),
        $c->get(HttpClient::class),
        $app->logger,
        $app->root,
    ));

    $c->set(MfaService::class, static fn (Container $c) => new MfaService(
        $db(),
        $crypto(),
        $app->settings,
        $c->get(Mailer::class),
        $c->get(RateLimiter::class),
        $c->get(AuditLog::class),
    ));

    $c->set(Authenticator::class, static fn (Container $c) => new Authenticator(
        $c->get(UserRepository::class),
        $c->get(Passwords::class),
        $c->get(MfaService::class),
        $c->get(RateLimiter::class),
        $app->settings,
        $c->get(AuditLog::class),
    ));

    $c->set(UserService::class, static fn (Container $c) => new UserService(
        $c->get(UserRepository::class),
        $c->get(Passwords::class),
        $c->get(PasswordTokens::class),
        $c->get(SessionManager::class),
        $c->get(Mailer::class),
        $c->get(RateLimiter::class),
        $c->get(AuditLog::class),
        $app->settings,
        $app->url,
    ));

    $c->set(SettingsRegistry::class, static fn (Container $c) => new SettingsRegistry(
        $app->settings,
        $c->get(AuditLog::class),
        $app->themes,
        $c->get(ModuleRegistry::class),
    ));

    $c->set(Scheduler::class, static function (Container $c) use ($db, $app): Scheduler {
        $scheduler = new Scheduler($db(), $app->logger, $app->root . '/var/cron.lock');

        $scheduler->add('mail.send', 1, static function () use ($c): string {
            $stats = $c->get(Mailer::class)->processQueue();

            return "{$stats['sent']} sent, {$stats['retry']} to retry, {$stats['failed']} failed";
        });
        $scheduler->add('sessions.purge', 60, static fn (): string => $c->get(SessionManager::class)->purge() . ' expired sessions removed');
        $scheduler->add('auth.purge', 60, static function () use ($c): string {
            $codes = $c->get(MfaService::class)->purge();
            $tokens = $c->get(PasswordTokens::class)->purge();
            $limits = $c->get(RateLimiter::class)->purge();

            return "{$codes} codes, {$tokens} password links, {$limits} rate-limit windows removed";
        });
        $scheduler->add('mail.purge', 1440, static fn (): string => $c->get(Mailer::class)->purge() . ' old emails removed');
        $scheduler->add('audit.purge', 1440, static function () use ($c, $app): string {
            $days = max(30, (int) $app->settings->get('audit.retention_days', 730));
            $removed = $c->get(AuditLog::class)->purgeOlderThan($days);
            if ($removed > 0) {
                $c->get(AuditLog::class)->record(Actor::cron(), 'audit.purge', null, null, ['removed' => $removed, 'retention_days' => $days]);
            }

            return "{$removed} audit rows older than {$days} days removed";
        });

        return $scheduler;
    });
};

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
use Kneppetelt\Auth\ApiTokenService;
use Kneppetelt\Auth\Authenticator;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Auth\PasswordTokens;
use Kneppetelt\Auth\Sso\EntraClient;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Auth\Sso\SsoService;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Container;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\HttpClient;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Cron\Scheduler;
use Kneppetelt\Files\FileService;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Receiving\ReceivingService;
use Kneppetelt\Scanning\ScanService;
use Kneppetelt\Sharing\GuestService;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Sharing\RecipientListService;
use Kneppetelt\Storage\StorageService;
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
    $c->set(Passwords::class, static fn () => new Passwords(
        max(12, (int) $app->settings->get('auth.password_min_length', 12)),
        max(16, (int) $app->settings->get('auth.break_glass.min_length', 20)),
    ));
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
        $c->get(Mailer::class),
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
        $app->db === null ? null : $c->get(ProviderService::class),
    ));

    // --- Phase 2: storage, spaces, groups, files -------------------------------
    $tmp = $app->root . '/var/tmp';
    $c->set(Policy::class, static fn () => new Policy($db()));
    $c->set(SpaceRepository::class, static fn () => new SpaceRepository($db()));
    $c->set(ItemRepository::class, static fn () => new ItemRepository($db()));
    $c->set(GroupRepository::class, static fn () => new GroupRepository($db()));
    $c->set(StorageService::class, static fn (Container $c) => new StorageService(
        $db(),
        $crypto(),
        $c->get(HttpClient::class),
        $c->get(ModuleRegistry::class),
        $c->get(AuditLog::class),
        $app->root,
    ));
    $c->set(FileService::class, static function (Container $c) use ($app, $tmp): FileService {
        $files = new FileService(
            $c->get(ItemRepository::class),
            $c->get(SpaceRepository::class),
            $c->get(StorageService::class),
            $c->get(Policy::class),
            $c->get(AuditLog::class),
            $app->settings,
            $tmp,
        );
        // Share links react to files being deleted or becoming sensitive.
        $files->onItemsChanged(static fn (array $ids, string $reason) => $c->get(LinkService::class)->itemsChanged($ids, $reason));

        return $files;
    });
    $c->set(\Kneppetelt\Files\ExpiryService::class, static fn (Container $c) => new \Kneppetelt\Files\ExpiryService(
        $db(),
        $c->get(ItemRepository::class),
        $c->get(SpaceRepository::class),
        $c->get(FileService::class),
        $c->get(UserRepository::class),
        $c->get(Mailer::class),
        $c->get(AuditLog::class),
        $app->settings,
        $app->url,
    ));
    $c->set(\Kneppetelt\Files\InboxCleanup::class, static fn (Container $c) => new \Kneppetelt\Files\InboxCleanup(
        $db(),
        $c->get(ItemRepository::class),
        $c->get(SpaceRepository::class),
        $c->get(FileService::class),
        $c->get(StorageService::class),
        $app->settings,
    ));
    $c->set(ScanService::class, static fn (Container $c) => new ScanService(
        $c->get(ModuleRegistry::class),
        $app->settings,
        $db(),
        $c->get(ItemRepository::class),
        $c->get(SpaceRepository::class),
        $c->get(StorageService::class),
        $c->get(AuditLog::class),
        $c->get(Mailer::class),
        $app->logger,
        $tmp,
    ));
    $c->set(UploadService::class, static fn (Container $c) => new UploadService(
        $db(),
        $c->get(ItemRepository::class),
        $c->get(SpaceRepository::class),
        $c->get(FileService::class),
        $c->get(ScanService::class),
        $app->settings,
        $tmp . '/uploads',
    ));
    $c->set(SpaceService::class, static function (Container $c) use ($db, $app): SpaceService {
        $spaces = new SpaceService(
            $db(),
            $c->get(SpaceRepository::class),
            $c->get(ItemRepository::class),
            $c->get(GroupRepository::class),
            $c->get(StorageService::class),
            $c->get(AuditLog::class),
            $app->settings,
            $c->get(Mailer::class),
            $c->get(Policy::class),
        );
        $spaces->onBecameSensitive(static fn (\Kneppetelt\Files\Space $space) => $c->get(LinkService::class)->spaceBecameSensitive($space));

        return $spaces;
    });

    // --- Phase 3: sharing ---------------------------------------------------------
    $c->set(LinkService::class, static fn (Container $c) => new LinkService(
        $db(),
        $crypto(),
        $c->get(SpaceRepository::class),
        $c->get(FileService::class),
        $c->get(UserRepository::class),
        $c->get(Mailer::class),
        $c->get(AuditLog::class),
        $app->settings,
        $app->url,
    ));
    $c->set(GuestService::class, static fn (Container $c) => new GuestService(
        $db(),
        $c->get(UserRepository::class),
        $c->get(UserService::class),
        $c->get(GroupRepository::class),
        $c->get(AuditLog::class),
    ));
    $c->set(\Kneppetelt\Sharing\AddressBook::class, static fn (Container $c) => new \Kneppetelt\Sharing\AddressBook(
        $db(),
        $c->get(GuestService::class),
    ));
    $c->set(RecipientListService::class, static fn (Container $c) => new RecipientListService($db(), $c->get(AuditLog::class)));

    // --- Phase 4: receiving ---------------------------------------------------------
    $c->set(\Kneppetelt\Help\HelpPages::class, static fn () => new \Kneppetelt\Help\HelpPages($app->root . '/docs/help'));
    $c->set(ApiTokenService::class, static fn (Container $c) => new ApiTokenService(
        $db(),
        $crypto(),
        $c->get(UserRepository::class),
        $c->get(AuditLog::class),
    ));
    $c->set(ProviderService::class, static fn (Container $c) => new ProviderService(
        $db(),
        $crypto(),
        $c->get(GroupRepository::class),
        $c->get(AuditLog::class),
    ));
    $c->set(EntraClient::class, static fn (Container $c) => new EntraClient($c->get(HttpClient::class), $app->root . '/var/cache'));
    $c->set(SsoService::class, static fn (Container $c) => new SsoService(
        $db(),
        $c->get(ProviderService::class),
        $c->get(EntraClient::class),
        $c->get(UserRepository::class),
        $c->get(GroupRepository::class),
        $c->get(Mailer::class),
        $c->get(AuditLog::class),
        $app->settings,
        $app->url,
    ));
    $c->set(ReceivingService::class, static fn (Container $c) => new ReceivingService(
        $db(),
        $crypto(),
        $c->get(SpaceRepository::class),
        $c->get(ItemRepository::class),
        $c->get(FileService::class),
        $c->get(UploadService::class),
        $c->get(UserRepository::class),
        $c->get(LinkService::class),
        $c->get(Mailer::class),
        $c->get(AuditLog::class),
        $app->settings,
        $app->url,
    ));
    $c->set(GroupService::class, static fn (Container $c) => new GroupService(
        $c->get(GroupRepository::class),
        $c->get(UserRepository::class),
        $c->get(ProviderService::class),
        $c->get(AuditLog::class),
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

        $scheduler->add('scan.pending', 1, static function () use ($c): string {
            $s = $c->get(ScanService::class)->scanPending();

            return "{$s['clean']} clean, {$s['infected']} infected, {$s['skipped']} skipped, {$s['failed']} failed";
        });
        $scheduler->add('uploads.cleanup', 60, static fn (): string => $c->get(UploadService::class)->cleanup() . ' abandoned uploads removed');
        $scheduler->add('quota.warn', 60, static fn (): string => $c->get(SpaceService::class)->quotaWarnings() . ' quota warnings sent');
        $scheduler->add('links.expire', 15, static fn (): string => $c->get(LinkService::class)->expireDue() . ' links ended');
        $scheduler->add('tokens.purge', 1440, static fn (): string => $c->get(ApiTokenService::class)->purge() . ' old API tokens deleted');
        $scheduler->add('links.purge', 1440, static fn (): string => $c->get(LinkService::class)->purgeEvents(
            (int) $app->settings->get('links.access_log_days', 365),
        ) . ' old link access records removed');
        $scheduler->add('requests.expire', 15, static fn (): string => $c->get(ReceivingService::class)->expireDue() . ' upload requests ended');
        $scheduler->add('requests.notify', 5, static fn (): string => $c->get(ReceivingService::class)->notifyPending() . ' received files reported');
        $expiry = static fn (): \Kneppetelt\Files\ExpiryService => $c->get(\Kneppetelt\Files\ExpiryService::class);
        $scheduler->add('items.expire', 60, static fn (): string => $expiry()->expireDue() . ' expired files moved to the trash');
        $scheduler->add('items.expiry_warn', 1440, static fn (): string => $expiry()->warnExpiring() . ' expiry warnings sent');
        $scheduler->add(
            'sso.certificates',
            1440,
            static fn (): string => $c->get(SsoService::class)->warnExpiringCertificates() . ' certificate warnings sent',
        );
        $scheduler->add(
            'inbox.cleanup',
            7 * 1440,
            static fn (): string => $c->get(\Kneppetelt\Files\InboxCleanup::class)->trashEmptyFolders() . ' empty inbox folders moved to the trash',
        );
        $scheduler->add('trash.purge', 1440, static fn (): string => $c->get(FileService::class)->purgeTrash() . ' items purged from the trash');

        return $scheduler;
    });
};

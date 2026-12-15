<?php
/**
 * Page layout. Receives the rendered page as $content (already-safe HTML).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $content
 * @var string $productName
 * @var array<string, array{id: string, name: string, type: string, css: string}> $themes
 * @var string $defaultTheme
 * @var string|null $userTheme
 * @var string|null $customCss
 * @var string $sourceUrl
 * @var string $year
 * @var string|null $title
 * @var \Kneppetelt\Users\User|null $currentUser
 * @var list<array{type: string, key: string, params: array<string, string|int>}> $flash
 * @var bool $showFooter
 * @var bool $navSharing
 * @var bool $navGuests
 * @var bool $navRequests
 */
?>
<!DOCTYPE html>
<html lang="en"
      data-themes="<?= $h->e(implode(' ', array_keys($themes))) ?>"
      data-theme-default="<?= $h->e($defaultTheme) ?>"
<?php if ($currentUser !== null) : ?>
      data-theme-user="<?= $h->e($userTheme ?? 'auto') ?>"
      data-theme-save="<?= $h->url('/account/theme') ?>"
<?php endif ?>
>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
<?php if ($currentUser !== null || !empty($csrfMeta)) : ?>
    <meta name="csrf-token" content="<?= $h->e($h->csrfToken()) ?>">
<?php endif ?>
    <title><?= isset($title) ? $h->e($title) . ' · ' : '' ?><?= $h->e($productName) ?></title>
    <link rel="icon" href="<?= $h->asset('assets/img/favicon.svg') ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= $h->asset('assets/css/base.css') ?>">
<?php foreach ($themes as $theme) : ?>
    <link rel="stylesheet" href="<?= $h->asset($theme['css']) ?>">
<?php endforeach ?>
<?php if ($customCss !== null) : ?>
    <link rel="stylesheet" href="<?= $h->asset($customCss) ?>">
<?php endif ?>
    <script src="<?= $h->asset('assets/js/theme.js') ?>"></script>
    <script src="<?= $h->asset('assets/js/app.js') ?>" defer></script>
</head>
<body>
    <a class="skip-link" href="#main"><?= $h->t('layout.skip_to_content') ?></a>
    <header class="site-header">
        <div class="container site-header__inner">
            <a class="brand" href="<?= $h->url('/') ?>"><?= $h->e($productName) ?></a>
            <button type="button" class="nav-toggle button--secondary" aria-expanded="false" aria-controls="site-menu" hidden><?= $h->t('layout.menu') ?></button>
            <div class="site-header__right" id="site-menu">
<?php if ($currentUser !== null) : ?>
            <nav class="site-nav" aria-label="<?= $h->t('layout.main_menu') ?>">
<?php if (!$currentUser->isGuest()) : ?>
                <a href="<?= $h->url('/app') ?>"><?= $h->t('nav.home') ?></a>
<?php endif ?>
<?php if ($navSharing) : ?>
                <a href="<?= $h->url('/app/shared') ?>"><?= $h->t('nav.shared') ?></a>
<?php if ($currentUser->isCorp()) : ?>
                <a href="<?= $h->url('/app/links') ?>"><?= $h->t('nav.links') ?></a>
                <a href="<?= $h->url('/app/lists') ?>"><?= $h->t('nav.lists') ?></a>
<?php endif ?>
<?php if ($navGuests) : ?>
                <a href="<?= $h->url('/app/guests') ?>"><?= $h->t('nav.guests') ?></a>
<?php endif ?>
<?php endif ?>
<?php if ($navRequests) : ?>
                <a href="<?= $h->url('/app/requests') ?>"><?= $h->t('nav.requests') ?></a>
<?php endif ?>
<?php if ($currentUser->isAdmin()) : ?>
                <a href="<?= $h->url('/admin') ?>"><?= $h->t('nav.admin') ?></a>
<?php endif ?>
                <a href="<?= $h->url('/help') ?>"><?= $h->t('nav.help') ?></a>
                <a href="<?= $h->url('/account') ?>"><?= $h->t('nav.account') ?></a>
                <form method="post" action="<?= $h->url('/logout') ?>" class="inline-form">
                    <?= $h->csrf() ?>
                    <button type="submit" class="link-button"><?= $h->t('nav.logout') ?></button>
                </form>
            </nav>
<?php else : ?>
            <nav class="site-nav" aria-label="<?= $h->t('layout.main_menu') ?>">
                <a href="<?= $h->url('/help') ?>"><?= $h->t('nav.help') ?></a>
            </nav>
<?php endif ?>
<?php if (count($themes) > 1) : ?>
            <label class="theme-picker">
                <span class="visually-hidden"><?= $h->t('layout.theme') ?></span>
                <select id="theme-select" title="<?= $h->t('layout.theme') ?>">
                    <option value="auto"><?= $h->t('layout.theme_auto') ?></option>
<?php foreach ($themes as $theme) : ?>
                    <option value="<?= $h->e($theme['id']) ?>"><?= $h->e($theme['name']) ?></option>
<?php endforeach ?>
                </select>
            </label>
<?php endif ?>
            </div>
        </div>
    </header>

    <main id="main" class="site-main container">
<?php foreach ($flash as $message) : ?>
        <div class="alert alert--<?= $h->e($message['type']) ?>" role="<?= $message['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= $h->t($message['key'], $message['params']) ?>
        </div>
<?php endforeach ?>
<?= $content ?>
    </main>

<?php if ($showFooter) : ?>
    <footer class="site-footer">
        <div class="container site-footer__inner">
            <p class="site-footer__legal">
                <?= $h->t('layout.powered_by') ?>
                · &copy; <?= $h->e($year) ?> J.T. Stokkeland
                · <a href="<?= $h->e($sourceUrl) ?>" rel="noopener"><?= $h->t('layout.source_code') ?></a>
                (<abbr title="GNU Affero General Public License v3.0">AGPL-3.0</abbr>)
            </p>
        </div>
    </footer>
<?php else : ?>
    <!-- Kneppetelt · © <?= $h->e($year) ?> J.T. Stokkeland · Source: <?= $h->e($sourceUrl) ?> (AGPL-3.0) -->
<?php endif ?>
</body>
</html>

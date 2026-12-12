<?php
/**
 * Page layout. Receives the rendered page as $content (already-safe HTML).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $content
 * @var string $productName
 * @var array<string, array{id: string, name: string, type: string, css: string}> $themes
 * @var string $defaultTheme
 * @var string|null $customCss
 * @var string $sourceUrl
 * @var string $year
 * @var string|null $title
 */
?>
<!DOCTYPE html>
<html lang="en" data-themes="<?= $h->e(implode(' ', array_keys($themes))) ?>" data-theme-default="<?= $h->e($defaultTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= isset($title) ? $h->e($title) . ' · ' : '' ?><?= $h->e($productName) ?></title>
    <link rel="stylesheet" href="<?= $h->asset('assets/css/base.css') ?>">
<?php foreach ($themes as $theme) : ?>
    <link rel="stylesheet" href="<?= $h->asset($theme['css']) ?>">
<?php endforeach ?>
<?php if ($customCss !== null) : ?>
    <link rel="stylesheet" href="<?= $h->asset($customCss) ?>">
<?php endif ?>
    <script src="<?= $h->asset('assets/js/theme.js') ?>"></script>
</head>
<body>
    <a class="skip-link" href="#main"><?= $h->t('layout.skip_to_content') ?></a>
    <header class="site-header">
        <div class="container site-header__inner">
            <a class="brand" href="<?= $h->url('/') ?>"><?= $h->e($productName) ?></a>
        </div>
    </header>

    <main id="main" class="site-main container">
<?= $content ?>
    </main>

    <footer class="site-footer">
        <div class="container site-footer__inner">
            <p class="site-footer__legal">
                <?= $h->t('layout.powered_by') ?>
                · &copy; <?= $h->e($year) ?> J.T. Stokkeland
                · <a href="<?= $h->e($sourceUrl) ?>" rel="noopener"><?= $h->t('layout.source_code') ?></a>
                (<abbr title="GNU Affero General Public License v3.0">AGPL-3.0</abbr>)
            </p>
<?php if (count($themes) > 1) : ?>
            <label class="theme-picker">
                <span><?= $h->t('layout.theme') ?></span>
                <select id="theme-select">
                    <option value="auto"><?= $h->t('layout.theme_auto') ?></option>
<?php foreach ($themes as $theme) : ?>
                    <option value="<?= $h->e($theme['id']) ?>"><?= $h->e($theme['name']) ?></option>
<?php endforeach ?>
                </select>
            </label>
<?php endif ?>
        </div>
    </footer>
</body>
</html>

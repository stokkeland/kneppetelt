<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $active
 */
$items = ['' => 'admin.nav.overview', '/users' => 'admin.nav.users', '/groups' => 'admin.nav.groups',
    '/spaces' => 'admin.nav.spaces', '/storages' => 'admin.nav.storages', '/sso' => 'admin.nav.sso', '/settings' => 'admin.nav.settings',
    '/modules' => 'admin.nav.modules', '/audit' => 'admin.nav.audit', '/mail' => 'admin.nav.mail'];
?>
<nav class="tabs" aria-label="<?= $h->t('admin.title') ?>">
<?php foreach ($items as $path => $label) : ?>
    <a href="<?= $h->url('/admin' . $path) ?>"<?= $active === $path ? ' aria-current="page"' : '' ?>><?= $h->t($label) ?></a>
<?php endforeach ?>
</nav>

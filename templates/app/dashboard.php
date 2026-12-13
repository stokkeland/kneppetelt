<?php
/**
 * Start page after login. File spaces arrive in phase 2.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Users\User $user
 */
?>
<section class="card">
    <h1><?= $h->t('dashboard.welcome', ['name' => $user->name()]) ?></h1>
    <p class="muted"><?= $h->t('dashboard.coming_soon') ?></p>
<?php if ($user->isAdmin()) : ?>
    <p><a class="button" href="<?= $h->url('/admin') ?>"><?= $h->t('nav.admin') ?></a></p>
<?php endif ?>
</section>

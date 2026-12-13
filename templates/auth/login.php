<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $email
 * @var string|null $error
 */
?>
<section class="card narrow">
    <h1><?= $h->t('login.title') ?></h1>
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error) ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url('/login') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('login.email') ?></span>
            <input type="email" name="email" value="<?= $h->e($email) ?>" autocomplete="username" required autofocus>
        </label>
        <label class="field">
            <span><?= $h->t('login.password') ?></span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit"><?= $h->t('login.submit') ?></button>
    </form>
    <p class="muted small"><a href="<?= $h->url('/password/forgot') ?>"><?= $h->t('login.forgot') ?></a></p>
</section>

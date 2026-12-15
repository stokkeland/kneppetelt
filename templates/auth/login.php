<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $email
 * @var string|null $error
 * @var list<array{uuid: string, name: string}> $providers
 * @var string $passwordOffer Authenticator::PASSWORD_*: form, link or hidden
 */
?>
<section class="card narrow">
    <h1><?= $h->t('login.title') ?></h1>
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error) ?></div>
<?php endif ?>
<?php if (!empty($providers)) : ?>
    <div class="sso-buttons">
<?php foreach ($providers as $provider) : ?>
        <a class="button button--block" href="<?= $h->url('/login/sso/' . $provider['uuid']) ?>"><?= $h->t('login.sso', ['name' => $provider['name']]) ?></a>
<?php endforeach ?>
    </div>
<?php endif ?>
<?php if ($passwordOffer === 'link') : ?>
    <p class="muted small"><a href="<?= $h->url('/login', ['password' => '1']) ?>"><?= $h->t('login.use_password') ?></a></p>
<?php elseif ($passwordOffer === 'form') : ?>
<?php if (!empty($providers)) : ?>
    <p class="divider"><span><?= $h->t('login.or_password') ?></span></p>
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
<?php endif ?>
</section>

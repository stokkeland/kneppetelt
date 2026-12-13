<?php
/**
 * Set a password from an invitation or reset link.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $purpose invite or reset
 * @var string $email
 * @var bool $breakGlass
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
?>
<section class="card narrow">
    <h1><?= $h->t($purpose === 'invite' ? 'set_password.title_invite' : 'set_password.title') ?></h1>
    <p class="muted"><?= $h->t('set_password.for', ['email' => $email]) ?></p>
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams ?? []) ?></div>
<?php endif ?>
    <form method="post" class="form">
        <?= $h->csrf() ?>
        <input type="email" name="username" value="<?= $h->e($email) ?>" autocomplete="username" hidden>
        <label class="field">
            <span><?= $h->t('set_password.new') ?></span>
            <input type="password" name="password" autocomplete="new-password" required autofocus>
            <small class="muted"><?= $h->t($breakGlass ? 'password.hint_break_glass' : 'password.hint') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('set_password.confirm') ?></span>
            <input type="password" name="password_confirm" autocomplete="new-password" required>
        </label>
        <button type="submit"><?= $h->t('set_password.submit') ?></button>
    </form>
</section>

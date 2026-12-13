<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Users\User $user
 * @var bool $hasTotp
 * @var int $recoveryLeft
 * @var bool $mfaRequired
 * @var array<string, array{id: string, name: string, type: string, css: string}> $themes
 */
?>
<h1><?= $h->t('account.title') ?></h1>

<div class="grid">
    <section class="card">
        <h2><?= $h->t('account.profile') ?></h2>
        <form method="post" action="<?= $h->url('/account/profile') ?>" class="form">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('account.email') ?></span>
                <input type="email" value="<?= $h->e($user->email) ?>" disabled>
            </label>
            <label class="field">
                <span><?= $h->t('account.name') ?></span>
                <input type="text" name="display_name" value="<?= $h->e($user->displayName ?? '') ?>" maxlength="200" autocomplete="name">
            </label>
            <label class="field">
                <span><?= $h->t('layout.theme') ?></span>
                <select name="theme">
                    <option value=""><?= $h->t('layout.theme_auto') ?></option>
<?php foreach ($themes as $theme) : ?>
                    <option value="<?= $h->e($theme['id']) ?>"<?= $user->theme === $theme['id'] ? ' selected' : '' ?>><?= $h->e($theme['name']) ?></option>
<?php endforeach ?>
                </select>
            </label>
            <label class="field">
                <span><?= $h->t('account.timezone') ?></span>
                <select name="timezone">
                    <option value=""><?= $h->t('account.timezone_auto') ?></option>
<?php foreach (\DateTimeZone::listIdentifiers() as $zone) : ?>
                    <option value="<?= $h->e($zone) ?>"<?= $user->timezone === $zone ? ' selected' : '' ?>><?= $h->e(str_replace('_', ' ', $zone)) ?></option>
<?php endforeach ?>
                </select>
                <small class="muted"><?= $h->t('account.timezone_help') ?></small>
            </label>
            <button type="submit"><?= $h->t('common.save') ?></button>
        </form>
    </section>

    <section class="card">
        <h2><?= $h->t('account.change_password') ?></h2>
        <form method="post" action="<?= $h->url('/account/password') ?>" class="form">
            <?= $h->csrf() ?>
            <input type="email" name="username" value="<?= $h->e($user->email) ?>" autocomplete="username" hidden>
            <label class="field">
                <span><?= $h->t('account.current_password') ?></span>
                <input type="password" name="current_password" autocomplete="current-password" required>
            </label>
            <label class="field">
                <span><?= $h->t('set_password.new') ?></span>
                <input type="password" name="new_password" autocomplete="new-password" required>
                <small class="muted"><?= $h->t($user->breakGlass ? 'password.hint_break_glass' : 'password.hint') ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('set_password.confirm') ?></span>
                <input type="password" name="new_password_confirm" autocomplete="new-password" required>
            </label>
            <button type="submit"><?= $h->t('account.change_password') ?></button>
        </form>
    </section>

    <section class="card">
        <h2><?= $h->t('account.security') ?></h2>
        <p><?= $h->t($mfaRequired ? 'account.mfa_required' : 'account.mfa_optional') ?></p>
        <dl class="facts">
            <dt><?= $h->t('account.authenticator') ?></dt>
            <dd><?= $h->t($hasTotp ? 'common.on' : 'common.off') ?></dd>
            <dt><?= $h->t('account.email_codes') ?></dt>
            <dd><?= $h->t($user->breakGlass ? 'common.off' : 'common.on') ?></dd>
<?php if ($hasTotp) : ?>
            <dt><?= $h->t('account.recovery_left') ?></dt>
            <dd><?= $h->e($recoveryLeft) ?></dd>
<?php endif ?>
        </dl>
        <p><a class="button" href="<?= $h->url('/account/totp') ?>"><?= $h->t($hasTotp ? 'account.totp_replace' : 'account.totp_setup') ?></a></p>
<?php if ($hasTotp) : ?>
        <form method="post" action="<?= $h->url('/account/recovery-codes') ?>" class="form form--compact">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('account.current_password') ?></span>
                <input type="password" name="current_password" autocomplete="current-password" required>
            </label>
            <div class="button-row">
                <button type="submit"><?= $h->t('account.recovery_regenerate') ?></button>
<?php if (!$user->breakGlass) : ?>
                <button type="submit" class="button--danger" formaction="<?= $h->url('/account/totp/remove') ?>"
                        data-confirm="<?= $h->t('account.totp_remove_confirm') ?>"><?= $h->t('account.totp_remove') ?></button>
<?php endif ?>
            </div>
        </form>
<?php endif ?>
    </section>
</div>

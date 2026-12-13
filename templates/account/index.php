<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Users\User $user
 * @var bool $hasTotp
 * @var int $recoveryLeft
 * @var bool $mfaRequired
 * @var int $rememberedDevices
 * @var int $rememberDays
 * @var list<array{id: int, uuid: string, user_id: int, name: string, scope: string, expires_at: string, last_used_at: ?string,
 *     last_used_ip: ?string, revoked_at: ?string, created_at: string}> $tokens
 * @var string|null $newToken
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
<?php if ($rememberDays > 0 || $rememberedDevices > 0) : ?>
        <p class="small"><?= $h->t('account.remembered_devices', ['count' => $rememberedDevices]) ?></p>
<?php if ($rememberedDevices > 0) : ?>
        <form method="post" action="<?= $h->url('/account/devices/forget') ?>" class="form--compact" data-confirm="<?= $h->t('account.forget_devices_confirm') ?>">
            <?= $h->csrf() ?>
            <button type="submit" class="button--secondary"><?= $h->t('account.forget_devices') ?></button>
        </form>
<?php endif ?>
<?php endif ?>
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
<?php if ($user->isCorp()) : ?>
    <section class="card" id="tokens">
        <h2><?= $h->t('token.title') ?></h2>
        <p class="muted small"><?= $h->t('token.intro') ?></p>
<?php if ($newToken !== null) : ?>
        <div class="alert alert--success" role="status">
            <p><?= $h->t('token.created') ?></p>
            <p class="copy-row"><code id="new-token"><?= $h->e($newToken) ?></code>
                <button type="button" class="button--secondary" data-copy="#new-token" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('common.copy') ?></button></p>
        </div>
<?php endif ?>
<?php if ($tokens !== []) : ?>
        <table class="table table--compact">
            <thead><tr><th><?= $h->t('token.name') ?></th><th><?= $h->t('token.scope') ?></th><th><?= $h->t('token.expires') ?></th><th><?= $h->t('token.last_used') ?></th><th></th></tr></thead>
            <tbody>
<?php foreach ($tokens as $token) : ?>
                <tr>
                    <td><?= $h->e($token['name']) ?></td>
                    <td><?= $h->t('token.scope.' . $token['scope']) ?></td>
                    <td class="small"><?= $h->datetime($token['expires_at']) ?></td>
                    <td class="small"><?= $token['last_used_at'] === null ? $h->t('common.never') : $h->datetime($token['last_used_at']) ?></td>
                    <td>
                        <form method="post" action="<?= $h->url('/account/tokens/revoke') ?>" data-confirm="<?= $h->t('token.revoke_confirm') ?>">
                            <?= $h->csrf() ?><input type="hidden" name="token" value="<?= $h->e($token['uuid']) ?>">
                            <button type="submit" class="link-button"><?= $h->t('token.revoke') ?></button>
                        </form>
                    </td>
                </tr>
<?php endforeach ?>
            </tbody>
        </table>
<?php endif ?>
        <form method="post" action="<?= $h->url('/account/tokens') ?>" class="form form--compact">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('token.name') ?></span>
                <input type="text" name="name" maxlength="100" required placeholder="<?= $h->t('token.name_placeholder') ?>">
            </label>
            <label class="field">
                <span><?= $h->t('token.scope') ?></span>
                <select name="scope">
                    <option value="write"><?= $h->t('token.scope.write') ?></option>
                    <option value="read"><?= $h->t('token.scope.read') ?></option>
                </select>
            </label>
            <label class="field">
                <span><?= $h->t('token.days') ?></span>
                <input type="number" name="days" min="1" max="365" value="90" required>
            </label>
            <button type="submit"><?= $h->t('token.create') ?></button>
        </form>
    </section>
<?php endif ?>
</div>

<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var \Kneppetelt\Users\User $user
 * @var \Kneppetelt\Users\User $currentUser
 * @var bool $hasTotp
 * @var int $recoveryLeft
 * @var list<array<string, mixed>> $identities
 */
$base = '/admin/users/' . $user->uuid;
?>
<h1><?= $h->e($user->name()) ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/users']) ?>

<div class="grid">
    <section class="card">
        <h2><?= $h->t('admin.users.details') ?></h2>
        <dl class="facts">
            <dt><?= $h->t('account.email') ?></dt><dd><?= $h->e($user->email) ?></dd>
            <dt><?= $h->t('admin.users.status') ?></dt>
            <dd>
                <?= $h->t('user.status.' . $user->status) ?>
<?php if ($user->isLocked()) : ?>
                <span class="badge badge--danger"><?= $h->t('user.locked_until') . ' ' . $h->datetime($user->lockedUntil) ?></span>
<?php endif ?>
            </dd>
            <dt><?= $h->t('admin.users.created_at') ?></dt><dd><?= $h->datetime($user->createdAt) ?></dd>
            <dt><?= $h->t('admin.users.last_login') ?></dt><dd><?= $h->datetime($user->lastLoginAt) ?: $h->t('common.never') ?></dd>
            <dt><?= $h->t('account.authenticator') ?></dt><dd><?= $h->t($hasTotp ? 'common.on' : 'common.off') ?><?= $hasTotp ? ' · ' . $h->t('admin.users.recovery_left', ['count' => $recoveryLeft]) : '' ?></dd>
<?php if ($user->breakGlass) : ?>
            <dt><?= $h->t('admin.users.break_glass') ?></dt><dd><span class="badge badge--warning"><?= $h->t('common.yes') ?></span></dd>
<?php endif ?>
        </dl>
<?php if ($user->isCorp()) : ?>
        <form method="post" action="<?= $h->url($base) ?>" class="form">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('account.name') ?></span>
                <input type="text" name="display_name" value="<?= $h->e($user->displayName ?? '') ?>" maxlength="200" required>
            </label>
            <label class="field">
                <span><?= $h->t('admin.users.type') ?></span>
                <select name="type">
<?php foreach (['staff', 'admin'] as $type) : ?>
                    <option value="<?= $type ?>"<?= $user->type === $type ? ' selected' : '' ?>><?= $h->t('user.type.' . $type) ?></option>
<?php endforeach ?>
                </select>
            </label>
            <button type="submit"><?= $h->t('common.save') ?></button>
        </form>
<?php endif ?>
    </section>

    <section class="card">
        <h2><?= $h->t('admin.users.actions') ?></h2>
        <div class="action-list">
<?php if ($user->status === 'invited') : ?>
            <form method="post" action="<?= $h->url($base . '/resend-invite') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--secondary"><?= $h->t('admin.users.resend_invite') ?></button>
            </form>
<?php endif ?>
<?php if ($user->isLocked()) : ?>
            <form method="post" action="<?= $h->url($base . '/unlock') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--secondary"><?= $h->t('admin.users.unlock') ?></button>
            </form>
<?php endif ?>
            <form method="post" action="<?= $h->url($base . '/reset-mfa') ?>" data-confirm="<?= $h->t('admin.users.reset_mfa_confirm') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--secondary"><?= $h->t('admin.users.reset_mfa') ?></button>
            </form>
<?php if ($user->status === 'disabled') : ?>
            <form method="post" action="<?= $h->url($base . '/enable') ?>">
                <?= $h->csrf() ?>
                <button type="submit"><?= $h->t('admin.users.enable') ?></button>
            </form>
<?php elseif ($user->id !== $currentUser->id) : ?>
            <form method="post" action="<?= $h->url($base . '/disable') ?>" data-confirm="<?= $h->t('admin.users.disable_confirm') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--danger"><?= $h->t('admin.users.disable') ?></button>
            </form>
<?php endif ?>
        </div>
<?php if ($identities !== []) : ?>
        <h2><?= $h->t('admin.users.identities') ?></h2>
        <ul class="plain-list">
<?php foreach ($identities as $identity) : ?>
            <li><?= $h->e($identity['provider_name']) ?>: <?= $h->e($identity['upn'] ?? $identity['external_email'] ?? '') ?>
                <span class="muted small"><?= $identity['last_login_at'] !== null ? $h->t('links.last_seen') . ' ' . $h->datetime((string) $identity['last_login_at']) : '' ?></span>
                <form method="post" action="<?= $h->url($base . '/unlink') ?>" class="inline-form" data-confirm="<?= $h->t('admin.users.unlink_confirm') ?>">
                    <?= $h->csrf() ?><input type="hidden" name="identity" value="<?= $h->e($identity['id']) ?>">
                    <button type="submit" class="link-button"><?= $h->t('admin.users.unlink') ?></button>
                </form>
            </li>
<?php endforeach ?>
        </ul>
<?php endif ?>
        <p class="muted small"><a href="<?= $h->url('/admin/audit', ['subject' => $user->uuid]) ?>"><?= $h->t('admin.users.audit_link') ?></a></p>
    </section>
</div>

<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{uuid: string, name: string}|null $provider
 * @var array{name: string, tenant_id: string, client_id: string, enabled: bool} $values
 * @var string $redirectUri
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
$action = '/admin/sso/' . ($provider['uuid'] ?? 'new');
?>
<h1><?= $provider === null ? $h->t('admin.sso.new') : $h->e($provider['name']) ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/sso']) ?>

<section class="card narrow-left">
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>
    <p class="muted small"><?= $h->t('admin.sso.form_help') ?></p>
    <p class="muted small"><?= $h->t('admin.sso.redirect_uri') ?> <code><?= $h->e($redirectUri) ?></code></p>
    <form method="post" action="<?= $h->url($action) ?>" class="form" autocomplete="off">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('admin.sso.name') ?></span>
            <input type="text" name="name" value="<?= $h->e($values['name']) ?>" maxlength="100" required>
            <small class="muted"><?= $h->t('admin.sso.name_help') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('admin.sso.tenant_id') ?></span>
            <input type="text" name="tenant_id" value="<?= $h->e($values['tenant_id']) ?>" required placeholder="00000000-0000-0000-0000-000000000000">
        </label>
        <label class="field">
            <span><?= $h->t('admin.sso.client_id') ?></span>
            <input type="text" name="client_id" value="<?= $h->e($values['client_id']) ?>" required placeholder="00000000-0000-0000-0000-000000000000">
        </label>
        <label class="field">
            <span><?= $h->t('admin.sso.client_secret') ?></span>
            <input type="password" name="client_secret" autocomplete="new-password" <?= $provider === null ? 'required' : '' ?>
                   placeholder="<?= $provider === null ? '' : $h->t('settings.secret_set') ?>">
            <small class="muted"><?= $h->t('admin.sso.secret_help') ?></small>
        </label>
        <label class="choice">
            <input type="checkbox" name="enabled" value="1"<?= $values['enabled'] ? ' checked' : '' ?>>
            <span><?= $h->t('admin.sso.enabled') ?></span>
        </label>
        <button type="submit"><?= $h->t('common.save') ?></button>
    </form>
<?php if ($provider !== null) : ?>
    <form method="post" action="<?= $h->url($action . '/delete') ?>" data-confirm="<?= $h->t('admin.sso.delete_confirm') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="button--danger"><?= $h->t('admin.sso.delete') ?></button>
    </form>
<?php endif ?>
</section>

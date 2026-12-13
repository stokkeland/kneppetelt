<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}|null $storage
 * @var string $driver
 * @var array<string, string> $values
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
$action = '/admin/storages/' . ($storage['uuid'] ?? 'new');
?>
<h1><?= $storage === null ? $h->t('admin.storages.new_' . ($driver === 'local' ? 'local' : 'azure')) : $h->e($storage['name']) ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/storages']) ?>

<section class="card narrow-left">
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams ?? []) ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url($action) ?>" class="form" autocomplete="off">
        <?= $h->csrf() ?>
        <input type="hidden" name="driver" value="<?= $h->e($driver) ?>">
        <label class="field">
            <span><?= $h->t('admin.storages.name') ?></span>
            <input type="text" name="name" value="<?= $h->e($values['name'] ?? '') ?>" maxlength="100" required>
        </label>
<?php if ($driver === 'local') : ?>
        <label class="field">
            <span><?= $h->t('admin.storages.root') ?></span>
            <input type="text" name="root" value="<?= $h->e($values['root'] ?? '') ?>" placeholder="/srv/kneppetelt/storage" required>
            <small class="muted"><?= $h->t('admin.storages.root_help') ?></small>
        </label>
<?php else : ?>
        <label class="field">
            <span><?= $h->t('admin.storages.account') ?></span>
            <input type="text" name="account" value="<?= $h->e($values['account'] ?? '') ?>" required>
        </label>
        <label class="field">
            <span><?= $h->t('admin.storages.container') ?></span>
            <input type="text" name="container" value="<?= $h->e($values['container'] ?? '') ?>" required>
        </label>
        <label class="field">
            <span><?= $h->t('admin.storages.key') ?></span>
            <input type="password" name="key" autocomplete="new-password" <?= $storage === null ? 'required' : '' ?>
                   placeholder="<?= $storage === null ? '' : $h->t('settings.secret_set') ?>">
            <small class="muted"><?= $h->t('admin.storages.key_help') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('admin.storages.endpoint') ?></span>
            <input type="text" name="endpoint" value="<?= $h->e($values['endpoint'] ?? '') ?>" placeholder="https://account.blob.core.windows.net">
            <small class="muted"><?= $h->t('admin.storages.endpoint_help') ?></small>
        </label>
<?php endif ?>
        <p class="muted small"><?= $h->t('admin.storages.tested_on_save') ?></p>
        <button type="submit"><?= $h->t('common.save') ?></button>
    </form>
</section>

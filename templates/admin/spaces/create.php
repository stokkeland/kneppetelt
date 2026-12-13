<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array<string, string> $values
 * @var list<array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}> $storages
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
?>
<h1><?= $h->t('admin.spaces.new') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/spaces']) ?>

<section class="card narrow-left">
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url('/admin/spaces/new') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('admin.spaces.name') ?></span>
            <input type="text" name="name" value="<?= $h->e($values['name']) ?>" maxlength="100" required>
        </label>
        <label class="field">
            <span><?= $h->t('admin.spaces.slug') ?></span>
            <input type="text" name="slug" value="<?= $h->e($values['slug']) ?>" pattern="[a-z0-9][a-z0-9-]*" maxlength="63" required>
            <small class="muted"><?= $h->t('admin.spaces.slug_help') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('admin.spaces.description') ?></span>
            <input type="text" name="description" value="<?= $h->e($values['description']) ?>" maxlength="500">
        </label>
        <label class="field">
            <span><?= $h->t('admin.storages.title') ?></span>
            <select name="storage_id" required>
<?php foreach ($storages as $storage) : ?>
                <option value="<?= $h->e($storage['id']) ?>"<?= (string) $storage['id'] === $values['storage_id'] ? ' selected' : '' ?>><?= $h->e($storage['name']) ?></option>
<?php endforeach ?>
            </select>
        </label>
        <label class="field">
            <span><?= $h->t('admin.spaces.root') ?></span>
            <input type="text" name="root_path" value="<?= $h->e($values['root_path']) ?>" maxlength="200" placeholder="<?= $h->t('admin.spaces.root_placeholder') ?>">
            <small class="muted"><?= $h->t('admin.spaces.root_help') ?></small>
        </label>
        <fieldset class="field">
            <legend><?= $h->t('admin.spaces.kind') ?></legend>
<?php foreach (['share', 'inbox'] as $kind) : ?>
            <label class="choice"><input type="radio" name="kind" value="<?= $kind ?>"<?= $values['kind'] === $kind ? ' checked' : '' ?>>
                <span><strong><?= $h->t('space.kind.' . $kind) ?></strong> <span class="muted">· <?= $h->t('space.kind.' . $kind . '.help') ?></span></span></label>
<?php endforeach ?>
        </fieldset>
        <fieldset class="field">
            <legend><?= $h->t('admin.spaces.classification') ?></legend>
<?php foreach (['standard', 'sensitive'] as $level) : ?>
            <label class="choice"><input type="radio" name="classification" value="<?= $level ?>"<?= $values['classification'] === $level ? ' checked' : '' ?>>
                <span><strong><?= $h->t('classification.' . $level) ?></strong> <span class="muted">· <?= $h->t('classification.' . $level . '.help') ?></span></span></label>
<?php endforeach ?>
            <p class="compliance-note" role="note"><?= $h->t('compliance.admin') ?> <a href="<?= $h->url('/help/sensitive-files') ?>"><?= $h->t('compliance.more') ?></a></p>
        </fieldset>
        <label class="field">
            <span><?= $h->t('admin.spaces.quota_gb') ?></span>
            <input type="number" name="quota_gb" value="<?= $h->e($values['quota_gb']) ?>" min="0.01" step="0.01">
            <small class="muted"><?= $h->t('admin.spaces.quota_help') ?></small>
        </label>
        <button type="submit"><?= $h->t('admin.spaces.create') ?></button>
    </form>
</section>

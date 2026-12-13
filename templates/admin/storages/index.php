<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>, spaces: int}> $storages
 */
?>
<h1><?= $h->t('admin.storages.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/storages']) ?>
<p class="muted"><?= $h->t('admin.storages.intro') ?></p>

<div class="button-row">
    <a class="button" href="<?= $h->url('/admin/storages/new', ['driver' => 'local']) ?>"><?= $h->t('admin.storages.new_local') ?></a>
    <a class="button button--secondary" href="<?= $h->url('/admin/storages/new', ['driver' => 'azure_blob']) ?>"><?= $h->t('admin.storages.new_azure') ?></a>
</div>

<?php if ($storages !== []) : ?>
<table class="table">
    <thead><tr><th><?= $h->t('admin.storages.name') ?></th><th><?= $h->t('admin.storages.driver') ?></th><th><?= $h->t('admin.storages.location') ?></th><th><?= $h->t('admin.spaces.title') ?></th><th></th></tr></thead>
    <tbody>
<?php foreach ($storages as $storage) : ?>
        <tr>
            <td>
                <a href="<?= $h->url('/admin/storages/' . $storage['uuid']) ?>"><?= $h->e($storage['name']) ?></a>
<?php if ($storage['settings'] === []) : ?>
                <span class="badge badge--danger"><?= $h->t('admin.storages.unreadable') ?></span>
<?php endif ?>
            </td>
            <td><?= $h->t('storage.driver.' . $storage['driver']) ?></td>
            <td class="small"><code><?= $h->e($storage['driver'] === 'local' ? ($storage['settings']['root'] ?? '') : ($storage['settings']['account'] ?? '') . ' / ' . ($storage['settings']['container'] ?? '')) ?></code></td>
            <td><?= $h->e($storage['spaces']) ?></td>
            <td>
                <form method="post" action="<?= $h->url('/admin/storages/' . $storage['uuid'] . '/test') ?>">
                    <?= $h->csrf() ?>
                    <button type="submit" class="button--secondary"><?= $h->t('admin.storages.test') ?></button>
                </form>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

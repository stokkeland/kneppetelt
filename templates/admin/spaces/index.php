<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array{space: \Kneppetelt\Files\Space, used: int, storage: string, groups: int}> $rows
 * @var bool $hasStorage
 */
?>
<h1><?= $h->t('admin.spaces.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/spaces']) ?>

<?php if (!$hasStorage) : ?>
<div class="alert alert--warning"><?= $h->t('admin.spaces.need_storage') ?> <a href="<?= $h->url('/admin/storages') ?>"><?= $h->t('admin.storages.title') ?></a></div>
<?php else : ?>
<p><a class="button" href="<?= $h->url('/admin/spaces/new') ?>"><?= $h->t('admin.spaces.new') ?></a></p>
<?php endif ?>

<?php if ($rows !== []) : ?>
<table class="table">
    <thead><tr><th><?= $h->t('admin.spaces.name') ?></th><th><?= $h->t('admin.spaces.kind') ?></th><th><?= $h->t('admin.spaces.usage') ?></th><th><?= $h->t('admin.storages.title') ?></th><th><?= $h->t('admin.groups.title') ?></th></tr></thead>
    <tbody>
<?php foreach ($rows as $row) :
    $space = $row['space']; ?>
        <tr>
            <td>
                <a href="<?= $h->url('/admin/spaces/' . $space->uuid) ?>"><?= $h->e($space->name) ?></a>
<?php if ($space->isSensitive()) : ?>
                <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
<?php if ($space->archivedAt !== null) : ?>
                <span class="badge badge--muted"><?= $h->t('admin.spaces.archived') ?></span>
<?php endif ?>
            </td>
            <td><?= $h->t('space.kind.' . $space->kind) ?></td>
            <td class="nowrap"><?= $h->bytes($row['used']) ?><?= $space->quotaBytes !== null ? ' / ' . $h->bytes($space->quotaBytes) : '' ?></td>
            <td><?= $h->e($row['storage']) ?></td>
            <td><?= $h->e($row['groups']) ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

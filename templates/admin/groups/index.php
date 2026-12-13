<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> $groups
 */
?>
<h1><?= $h->t('admin.groups.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/groups']) ?>
<p class="muted"><?= $h->t('admin.groups.intro') ?></p>

<form method="post" action="<?= $h->url('/admin/groups') ?>" class="inline-fields">
    <?= $h->csrf() ?>
    <input type="text" name="name" maxlength="100" required placeholder="<?= $h->t('admin.groups.name') ?>" aria-label="<?= $h->t('admin.groups.name') ?>">
    <input type="text" name="description" maxlength="500" placeholder="<?= $h->t('admin.spaces.description') ?>" aria-label="<?= $h->t('admin.spaces.description') ?>">
    <button type="submit"><?= $h->t('admin.groups.create') ?></button>
</form>

<?php if ($groups !== []) : ?>
<table class="table">
    <thead><tr><th><?= $h->t('admin.groups.name') ?></th><th><?= $h->t('admin.groups.members') ?></th><th><?= $h->t('admin.spaces.title') ?></th></tr></thead>
    <tbody>
<?php foreach ($groups as $group) : ?>
        <tr>
            <td><a href="<?= $h->url('/admin/groups/' . $group['uuid']) ?>"><?= $h->e($group['name']) ?></a><?= $group['description'] !== null ? '<br><span class="muted small">' . $h->e($group['description']) . '</span>' : '' ?></td>
            <td><?= $h->e($group['members']) ?></td>
            <td><?= $h->e($group['spaces']) ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<\Kneppetelt\Users\User> $users
 * @var int $total
 * @var array{q: string, type: string, status: string} $filters
 * @var int $page
 * @var int $pages
 */
?>
<h1><?= $h->t('admin.users.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/users']) ?>

<div class="toolbar">
    <form method="get" action="<?= $h->url('/admin/users') ?>" class="filters">
        <input type="search" name="q" value="<?= $h->e($filters['q']) ?>" placeholder="<?= $h->t('admin.users.search') ?>" aria-label="<?= $h->t('admin.users.search') ?>">
        <select name="type" aria-label="<?= $h->t('admin.users.type') ?>">
            <option value=""><?= $h->t('admin.users.all_types') ?></option>
<?php foreach (['admin', 'staff', 'guest'] as $type) : ?>
            <option value="<?= $type ?>"<?= $filters['type'] === $type ? ' selected' : '' ?>><?= $h->t('user.type.' . $type) ?></option>
<?php endforeach ?>
        </select>
        <select name="status" aria-label="<?= $h->t('admin.users.status') ?>">
            <option value=""><?= $h->t('admin.users.all_statuses') ?></option>
<?php foreach (['invited', 'active', 'disabled'] as $status) : ?>
            <option value="<?= $status ?>"<?= $filters['status'] === $status ? ' selected' : '' ?>><?= $h->t('user.status.' . $status) ?></option>
<?php endforeach ?>
        </select>
        <button type="submit" class="button--secondary"><?= $h->t('common.filter') ?></button>
    </form>
    <a class="button" href="<?= $h->url('/admin/users/new') ?>"><?= $h->t('admin.users.new') ?></a>
</div>

<p class="muted small"><?= $h->t('admin.users.count', ['count' => $total]) ?></p>
<table class="table">
    <thead>
        <tr><th><?= $h->t('account.name') ?></th><th><?= $h->t('account.email') ?></th><th><?= $h->t('admin.users.type') ?></th><th><?= $h->t('admin.users.status') ?></th><th><?= $h->t('admin.users.last_login') ?></th></tr>
    </thead>
    <tbody>
<?php foreach ($users as $user) : ?>
        <tr>
            <td><a href="<?= $h->url('/admin/users/' . $user->uuid) ?>"><?= $h->e($user->name()) ?></a></td>
            <td><?= $h->e($user->email) ?></td>
            <td><?= $h->t('user.type.' . $user->type) ?></td>
            <td>
                <span class="badge badge--<?= $user->status === 'active' ? 'success' : ($user->status === 'disabled' ? 'muted' : 'info') ?>"><?= $h->t('user.status.' . $user->status) ?></span>
<?php if ($user->isLocked()) : ?>
                <span class="badge badge--danger"><?= $h->t('user.locked') ?></span>
<?php endif ?>
            </td>
            <td><?= $h->datetime($user->lastLoginAt) ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?= $partial('partials/pager', ['path' => '/admin/users', 'query' => $filters, 'page' => $page, 'pages' => $pages]) ?>

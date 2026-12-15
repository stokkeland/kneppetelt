<?php
/**
 * Group page for admins (/admin/groups/...) and the group's managers (/app/groups/...).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{id: int, uuid: string, name: string, description: ?string} $group
 * @var list<array{user_id: int, uuid: string, email: string, name: ?string, status: string, role: string}> $members
 * @var list<array{id: int, uuid: string, name: string, slug: string, role: string}> $spaces
 * @var bool $asAdmin
 * @var string $base
 * @var list<string> $roles
 */
?>
<h1><?= $h->e($group['name']) ?></h1>
<?php if ($asAdmin) : ?>
<?= $partial('partials/admin_nav', ['active' => '/groups']) ?>
<?php endif ?>

<section class="card">
    <h2><?= $h->t('admin.groups.spaces') ?></h2>
<?php if ($spaces === []) : ?>
    <p class="muted"><?= $h->t('admin.groups.no_spaces') ?></p>
<?php else : ?>
    <ul class="plain-list">
<?php foreach ($spaces as $space) : ?>
        <li><a href="<?= $h->url($asAdmin ? '/admin/spaces/' . $space['uuid'] : '/app/spaces/' . $space['slug']) ?>"><?= $h->e($space['name']) ?></a> <span class="muted small">· <?= $h->t('role.' . $space['role']) ?></span></li>
<?php endforeach ?>
    </ul>
<?php endif ?>
<?php if ($asAdmin) : ?>
    <p class="muted small"><?= $h->t('admin.groups.grant_help') ?></p>
<?php endif ?>
</section>

<section class="card group-members">
    <h2><?= $h->t('admin.groups.members') ?></h2>
<?php if ($members === []) : ?>
    <p class="muted"><?= $h->t('admin.groups.no_members') ?></p>
<?php else : ?>
    <table class="table table--compact">
        <tbody>
<?php foreach ($members as $member) : ?>
            <tr>
                <td class="member-name"><?= $h->e($member['name'] ?? $member['email']) ?><br><span class="muted small"><?= $h->e($member['email']) ?><?= $member['status'] !== 'active' ? ' · ' . $h->t('user.status.' . $member['status']) : '' ?></span></td>
                <td>
                    <form method="post" action="<?= $h->url($base . '/member') ?>" class="inline-fields">
                        <?= $h->csrf() ?>
                        <input type="hidden" name="email" value="<?= $h->e($member['email']) ?>">
                        <select name="role" aria-label="<?= $h->t('admin.groups.role') ?>">
<?php foreach ($roles as $role) : ?>
                            <option value="<?= $role ?>"<?= $member['role'] === $role ? ' selected' : '' ?>><?= $h->t('group_role.' . $role) ?></option>
<?php endforeach ?>
                        </select>
                        <button type="submit" class="button--secondary"><?= $h->t('common.save') ?></button>
                    </form>
                </td>
                <td>
                    <form method="post" action="<?= $h->url($base . '/remove') ?>" data-confirm="<?= $h->t('admin.groups.remove_confirm', ['email' => $member['email']]) ?>">
                        <?= $h->csrf() ?>
                        <input type="hidden" name="user" value="<?= $h->e($member['uuid']) ?>">
                        <button type="submit" class="link-button"><?= $h->t('admin.groups.remove') ?></button>
                    </form>
                </td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
    <h3><?= $h->t('admin.groups.add_member') ?></h3>
    <form method="post" action="<?= $h->url($base . '/member') ?>" class="inline-fields">
        <?= $h->csrf() ?>
        <input type="email" name="email" required data-suggest="<?= $h->url('/app/suggest', ['for' => 'staff']) ?>" placeholder="<?= $h->t('account.email') ?>" aria-label="<?= $h->t('account.email') ?>">
        <select name="role" aria-label="<?= $h->t('admin.groups.role') ?>">
<?php foreach ($roles as $role) : ?>
            <option value="<?= $role ?>"<?= $role === 'member' ? ' selected' : '' ?>><?= $h->t('group_role.' . $role) ?></option>
<?php endforeach ?>
        </select>
        <button type="submit"><?= $h->t('admin.groups.add') ?></button>
    </form>
    <dl class="facts small roles-help">
<?php foreach ($roles as $role) : ?>
        <dt><?= $h->t('group_role.' . $role) ?></dt><dd class="muted"><?= $h->t('group_role.' . $role . '.help') ?></dd>
<?php endforeach ?>
    </dl>
</section>
<?php if ($asAdmin) : ?>

<section class="card">
    <h2><?= $h->t('admin.groups.settings') ?></h2>
    <form method="post" action="<?= $h->url($base . '/update') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field"><span><?= $h->t('admin.groups.name') ?></span>
            <input type="text" name="name" value="<?= $h->e($group['name']) ?>" maxlength="100" required></label>
        <label class="field"><span><?= $h->t('admin.spaces.description') ?></span>
            <input type="text" name="description" value="<?= $h->e($group['description'] ?? '') ?>" maxlength="500"></label>
        <button type="submit"><?= $h->t('common.save') ?></button>
    </form>
    <form method="post" action="<?= $h->url($base . '/delete') ?>" data-confirm="<?= $h->t('admin.groups.delete_confirm') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="button--danger"><?= $h->t('admin.groups.delete') ?></button>
    </form>
</section>
<?php endif ?>
<script src="<?= $h->asset('assets/js/suggest.js') ?>" defer></script>

<?php
/**
 * Guests and guest lists of the groups the user manages (admins: all).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{id: int, uuid: string, name: string, description: ?string}> $groups
 * @var list<array{user: \Kneppetelt\Users\User, group: ?string, group_uuid: ?string}> $guests
 * @var list<array{uuid: string, name: string, group: string, members: list<array{uuid: string, email: string, name: ?string}>}> $lists
 */
$groupSelect = static function () use ($groups, $h): string {
    $html = '<select name="group" aria-label="' . $h->t('guests.group') . '">';
    foreach ($groups as $g) {
        $html .= '<option value="' . $h->e($g['uuid']) . '">' . $h->e($g['name']) . '</option>';
    }

    return $html . '</select>';
};
?>
<h1><?= $h->t('guests.title') ?></h1>
<p class="muted"><?= $h->t('guests.intro') ?></p>

<?php if ($groups === []) : ?>
<div class="alert alert--info" role="status">
    <p><?= $h->t('guests.need_group') ?></p>
    <p><a class="button" href="<?= $h->url('/admin/groups') ?>"><?= $h->t('guests.create_group') ?></a></p>
</div>
<?php else : ?>
<section class="card">
    <h2><?= $h->t('guests.invite') ?></h2>
    <form method="post" action="<?= $h->url('/app/guests') ?>" class="inline-fields">
        <?= $h->csrf() ?>
        <input type="email" name="email" required placeholder="<?= $h->t('account.email') ?>" aria-label="<?= $h->t('account.email') ?>">
        <input type="text" name="name" maxlength="200" placeholder="<?= $h->t('account.name') ?>" aria-label="<?= $h->t('account.name') ?>">
        <?= $groupSelect() ?>
        <button type="submit"><?= $h->t('guests.invite_button') ?></button>
    </form>
</section>
<?php endif ?>

<?php if ($guests !== []) : ?>
<table class="table">
    <thead><tr><th><?= $h->t('account.email') ?></th><th><?= $h->t('guests.group') ?></th><th><?= $h->t('admin.users.status') ?></th><th></th></tr></thead>
    <tbody>
<?php foreach ($guests as $row) :
    $guest = $row['user']; ?>
        <tr>
            <td><?= $h->e($guest->email) ?><?= $guest->displayName !== null ? '<br><span class="muted small">' . $h->e($guest->displayName) . '</span>' : '' ?></td>
            <td>
<?php if (count($groups) > 1 || ($groups !== [] && $row['group_uuid'] === null)) : ?>
                <form method="post" action="<?= $h->url('/app/guests/' . $guest->uuid . '/move') ?>" class="inline-fields">
                    <?= $h->csrf() ?>
                    <select name="group" aria-label="<?= $h->t('guests.group') ?>">
<?php if ($row['group_uuid'] === null) : ?>
                        <option value=""><?= $h->t('guests.group_gone') ?></option>
<?php endif ?>
<?php foreach ($groups as $g) : ?>
                        <option value="<?= $h->e($g['uuid']) ?>"<?= $g['uuid'] === $row['group_uuid'] ? ' selected' : '' ?>><?= $h->e($g['name']) ?></option>
<?php endforeach ?>
                    </select>
                    <button type="submit" class="button--secondary"><?= $h->t('guests.move') ?></button>
                </form>
<?php else : ?>
                <?= $row['group'] === null ? $h->t('guests.group_gone') : $h->e($row['group']) ?>

<?php endif ?>
            </td>
            <td><?= $h->t('user.status.' . $guest->status) ?></td>
            <td class="nowrap">
<?php foreach ($guest->status === 'invited' ? ['resend-invite', 'disable'] : ($guest->status === 'disabled' ? ['enable'] : ['disable']) as $action) : ?>
                <form method="post" action="<?= $h->url('/app/guests/' . $guest->uuid . '/' . $action) ?>" class="inline-form">
                    <?= $h->csrf() ?>
                    <button type="submit" class="link-button"><?= $h->t('guests.action.' . $action) ?></button>
                </form>
<?php endforeach ?>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

<h2><?= $h->t('guests.lists') ?></h2>
<p class="muted small"><?= $h->t('guests.lists_intro') ?></p>
<?php if ($groups !== []) : ?>
<form method="post" action="<?= $h->url('/app/guest-lists') ?>" class="inline-fields">
    <?= $h->csrf() ?>
    <input type="text" name="name" maxlength="100" required placeholder="<?= $h->t('guests.list_name') ?>" aria-label="<?= $h->t('guests.list_name') ?>">
    <?= $groupSelect() ?>
    <button type="submit" class="button--secondary"><?= $h->t('guests.create_list') ?></button>
</form>
<?php endif ?>
<div class="grid">
<?php foreach ($lists as $list) : ?>
    <section class="card">
        <h3><?= $h->e($list['name']) ?> <span class="muted small">· <?= $h->e($list['group']) ?></span></h3>
        <ul class="plain-list">
<?php foreach ($list['members'] as $member) : ?>
            <li><?= $h->e($member['email']) ?>
                <form method="post" action="<?= $h->url('/app/guest-lists/' . $list['uuid'] . '/remove') ?>" class="inline-form">
                    <?= $h->csrf() ?><input type="hidden" name="user" value="<?= $h->e($member['uuid']) ?>">
                    <button type="submit" class="link-button"><?= $h->t('admin.groups.remove') ?></button>
                </form>
            </li>
<?php endforeach ?>
        </ul>
        <form method="post" action="<?= $h->url('/app/guest-lists/' . $list['uuid'] . '/add') ?>" class="inline-fields">
            <?= $h->csrf() ?>
            <input type="email" name="email" required data-suggest="<?= $h->url('/app/suggest', ['for' => 'guests', 'list' => $list['uuid']]) ?>" placeholder="<?= $h->t('guests.guest_email') ?>" aria-label="<?= $h->t('guests.guest_email') ?>">
            <button type="submit" class="button--secondary"><?= $h->t('admin.groups.add') ?></button>
        </form>
        <form method="post" action="<?= $h->url('/app/guest-lists/' . $list['uuid'] . '/delete') ?>" data-confirm="<?= $h->t('guests.delete_list_confirm') ?>">
            <?= $h->csrf() ?>
            <button type="submit" class="link-button"><?= $h->t('guests.delete_list') ?></button>
        </form>
    </section>
<?php endforeach ?>
</div>
<script src="<?= $h->asset('assets/js/suggest.js') ?>" defer></script>

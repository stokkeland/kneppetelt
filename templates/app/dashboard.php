<?php
/**
 * Start page after sign-in: the spaces this user can open.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Users\User $user
 * @var list<array{space: \Kneppetelt\Files\Space, roles: list<string>, used: int}> $spaces
 * @var list<array{id: int, uuid: string, name: string, description: ?string}> $managedGroups
 */
?>
<h1><?= $h->t('dashboard.welcome', ['name' => $user->name()]) ?></h1>

<?php if ($spaces === []) : ?>
<section class="card">
    <p class="muted"><?= $h->t($user->isAdmin() ? 'dashboard.no_spaces_admin' : 'dashboard.no_spaces') ?></p>
<?php if ($user->isAdmin()) : ?>
    <p><a class="button" href="<?= $h->url('/admin/spaces') ?>"><?= $h->t('admin.spaces.title') ?></a></p>
<?php endif ?>
</section>
<?php else : ?>
<div class="space-grid">
<?php foreach ($spaces as $entry) :
    $space = $entry['space']; ?>
    <a class="space-card" href="<?= $h->url('/app/spaces/' . $space->slug) ?>">
        <span class="space-card__name"><?= $h->e($space->name) ?></span>
        <span class="space-card__badges">
<?php if ($space->isSensitive()) : ?>
            <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
<?php if ($space->isInbox()) : ?>
            <span class="badge badge--info"><?= $h->t('space.kind.inbox') ?></span>
<?php endif ?>
        </span>
<?php if ($space->description !== null) : ?>
        <span class="muted small"><?= $h->e($space->description) ?></span>
<?php endif ?>
        <span class="muted small">
            <?= $h->e(implode(', ', array_map(static fn (string $r): string => $h->text('role.' . $r), $entry['roles']))) ?>
            · <?= $h->bytes($entry['used']) ?><?= $space->quotaBytes !== null ? ' / ' . $h->bytes($space->quotaBytes) : '' ?>
        </span>
    </a>
<?php endforeach ?>
</div>
<?php endif ?>

<?php if ($managedGroups !== []) : ?>
<section class="card">
    <h2><?= $h->t('dashboard.my_groups') ?></h2>
    <ul>
<?php foreach ($managedGroups as $group) : ?>
        <li><a href="<?= $h->url('/app/groups/' . $group['uuid']) ?>"><?= $h->e($group['name']) ?></a></li>
<?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var \Kneppetelt\Files\Space $space
 * @var int $used
 * @var array{id: int, uuid: string, name: string, driver: string, settings: array<string, string>}|null $storage
 * @var list<array{id: int, uuid: string, name: string, role: string}> $granted
 * @var list<string> $roles
 * @var list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> $otherGroups
 * @var array<string, mixed>|null $reindex
 * @var int $siteExpiryDays
 */
$base = '/admin/spaces/' . $space->uuid;
?>
<h1><?= $h->e($space->name) ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/spaces']) ?>

<div class="grid">
    <section class="card">
        <h2><?= $h->t('admin.users.details') ?></h2>
        <dl class="facts">
            <dt><?= $h->t('admin.spaces.slug') ?></dt><dd><a href="<?= $h->url('/app/spaces/' . $space->slug) ?>"><code><?= $h->e($space->slug) ?></code></a></dd>
            <dt><?= $h->t('admin.spaces.kind') ?></dt><dd><?= $h->t('space.kind.' . $space->kind) ?></dd>
            <dt><?= $h->t('admin.storages.title') ?></dt><dd><?= $h->e($storage['name'] ?? '?') ?> · <code><?= $h->e($space->rootPath) ?></code></dd>
            <dt><?= $h->t('admin.spaces.usage') ?></dt><dd><?= $h->bytes($used) ?><?= $space->quotaBytes !== null ? ' / ' . $h->bytes($space->quotaBytes) : ' (' . $h->t('admin.spaces.unlimited') . ')' ?></dd>
        </dl>
        <form method="post" action="<?= $h->url($base) ?>" class="form">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('admin.spaces.name') ?></span>
                <input type="text" name="name" value="<?= $h->e($space->name) ?>" maxlength="100" required>
            </label>
            <label class="field">
                <span><?= $h->t('admin.spaces.description') ?></span>
                <input type="text" name="description" value="<?= $h->e($space->description ?? '') ?>" maxlength="500">
            </label>
            <label class="field">
                <span><?= $h->t('admin.spaces.classification') ?></span>
                <select name="classification">
<?php foreach (['standard', 'sensitive'] as $level) : ?>
                    <option value="<?= $level ?>"<?= $space->classification === $level ? ' selected' : '' ?>><?= $h->t('classification.' . $level) ?></option>
<?php endforeach ?>
                </select>
            </label>
<?php if ($space->isSensitive()) : ?>
            <label class="field">
                <span><?= $h->t('files.reason') ?></span>
                <input type="text" name="reason" maxlength="500">
                <small class="muted"><?= $h->t('admin.spaces.lower_help') ?></small>
            </label>
<?php endif ?>
            <label class="field">
                <span><?= $h->t('admin.spaces.quota_gb') ?></span>
                <input type="number" name="quota_gb" value="<?= $space->quotaBytes === null ? '' : $h->e(round($space->quotaBytes / 1024 ** 3, 2)) ?>" min="0.01" step="0.01">
                <small class="muted"><?= $h->t('admin.spaces.quota_help') ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('admin.spaces.expiry_days') ?></span>
                <input type="number" name="expiry_days" min="0" max="3650" value="<?= $h->e($space->defaultExpiryDays ?? '') ?>" placeholder="<?= $h->e($siteExpiryDays) ?>">
                <small class="muted"><?= $h->t('admin.spaces.expiry_help', ['days' => $siteExpiryDays]) ?></small>
            </label>
            <button type="submit"><?= $h->t('common.save') ?></button>
        </form>
    </section>

    <section class="card">
        <h2><?= $h->t('admin.spaces.access') ?></h2>
<?php if ($granted === []) : ?>
        <p class="muted"><?= $h->t('admin.spaces.no_groups') ?></p>
<?php else : ?>
        <ul class="plain-list">
<?php foreach ($granted as $group) : ?>
            <li>
                <a href="<?= $h->url('/admin/groups/' . $group['uuid']) ?>"><?= $h->e($group['name']) ?></a>
                <form method="post" action="<?= $h->url($base . '/grant') ?>" class="inline-fields">
                    <?= $h->csrf() ?>
                    <input type="hidden" name="group" value="<?= $h->e($group['uuid']) ?>">
                    <select name="role" aria-label="<?= $h->t('admin.spaces.role') ?>">
<?php foreach ($roles as $role) : ?>
                        <option value="<?= $role ?>"<?= $group['role'] === $role ? ' selected' : '' ?>><?= $h->t('role.' . $role) ?></option>
<?php endforeach ?>
                    </select>
                    <button type="submit" class="button--secondary"><?= $h->t('common.save') ?></button>
                </form>
                <form method="post" action="<?= $h->url($base . '/revoke') ?>" class="inline-form">
                    <?= $h->csrf() ?>
                    <input type="hidden" name="group" value="<?= $h->e($group['uuid']) ?>">
                    <button type="submit" class="link-button"><?= $h->t('admin.spaces.revoke') ?></button>
                </form>
            </li>
<?php endforeach ?>
        </ul>
<?php endif ?>
<?php if ($otherGroups !== []) : ?>
        <form method="post" action="<?= $h->url($base . '/grant') ?>" class="inline-fields">
            <?= $h->csrf() ?>
            <select name="group" aria-label="<?= $h->t('admin.groups.title') ?>">
<?php foreach ($otherGroups as $group) : ?>
                <option value="<?= $h->e($group['uuid']) ?>"><?= $h->e($group['name']) ?></option>
<?php endforeach ?>
            </select>
            <select name="role" aria-label="<?= $h->t('admin.spaces.role') ?>">
<?php foreach ($roles as $role) : ?>
                <option value="<?= $role ?>"<?= $role === 'contributor' ? ' selected' : '' ?>><?= $h->t('role.' . $role) ?></option>
<?php endforeach ?>
            </select>
            <button type="submit" class="button--secondary"><?= $h->t('admin.spaces.grant') ?></button>
        </form>
<?php elseif ($granted !== []) : ?>
        <p class="muted small"><?= $h->t('admin.spaces.all_granted') ?> <a href="<?= $h->url('/admin/groups') ?>"><?= $h->t('admin.spaces.create_group') ?></a></p>
<?php endif ?>
        <p class="muted small"><?= $h->t('admin.spaces.access_help') ?></p>
        <dl class="facts small roles-help">
<?php foreach ($roles as $role) : ?>
            <dt><?= $h->t('role.' . $role) ?></dt><dd class="muted"><?= $h->t('role.' . $role . '.help') ?></dd>
<?php endforeach ?>
        </dl>

        <h2><?= $h->t('admin.spaces.maintenance') ?></h2>
<?php if (is_array($reindex)) : ?>
        <?= $partial('partials/pickup_result', ['result' => $reindex]) ?>
<?php endif ?>
        <div class="action-list">
            <form method="post" action="<?= $h->url($base . '/reindex') ?>" data-confirm="<?= $h->t('admin.spaces.reindex_confirm') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--secondary"><?= $h->t('admin.spaces.reindex') ?></button>
            </form>
            <form method="post" action="<?= $h->url($base . '/' . ($space->archivedAt === null ? 'archive' : 'unarchive')) ?>"
                  <?= $space->archivedAt === null ? 'data-confirm="' . $h->t('admin.spaces.archive_confirm') . '"' : '' ?>>
                <?= $h->csrf() ?>
                <button type="submit" class="button--secondary"><?= $h->t($space->archivedAt === null ? 'admin.spaces.archive' : 'admin.spaces.unarchive') ?></button>
            </form>
        </div>
        <p class="muted small"><?= $h->t('admin.spaces.reindex_help') ?></p>

        <h3><?= $h->t('admin.spaces.external') ?></h3>
        <p class="small"><?= $h->t($space->externalUploads ? 'admin.spaces.external_on' : 'admin.spaces.external_off') ?></p>
        <form method="post" action="<?= $h->url($base . '/' . ($space->externalUploads ? 'external-off' : 'external-on')) ?>">
            <?= $h->csrf() ?>
            <button type="submit" class="button--secondary"><?= $h->t($space->externalUploads ? 'admin.spaces.external_disable' : 'admin.spaces.external_enable') ?></button>
        </form>
        <p class="muted small"><?= $h->t('admin.spaces.external_help') ?></p>
    </section>
</div>

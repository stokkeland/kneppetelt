<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array{id: string, kind: string, default: bool, required: bool, enabled: bool, hardDisabled: bool}> $modules
 */
?>
<h1><?= $h->t('admin.modules.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/modules']) ?>
<p class="muted"><?= $h->t('admin.modules.intro') ?></p>

<table class="table">
    <thead><tr><th><?= $h->t('admin.modules.module') ?></th><th><?= $h->t('admin.modules.kind') ?></th><th><?= $h->t('admin.modules.state') ?></th><th></th></tr></thead>
    <tbody>
<?php foreach ($modules as $module) : ?>
        <tr>
            <td><strong><?= $h->t('module.' . $module['id']) ?></strong><br><span class="muted small"><?= $h->t('module.' . $module['id'] . '.help') ?></span></td>
            <td><?= $h->t('module.kind.' . $module['kind']) ?></td>
            <td>
<?php if ($module['hardDisabled']) : ?>
                <span class="badge badge--muted"><?= $h->t('admin.modules.hard_disabled') ?></span>
<?php else : ?>
                <span class="badge badge--<?= $module['enabled'] ? 'success' : 'muted' ?>"><?= $h->t($module['enabled'] ? 'common.on' : 'common.off') ?></span>
<?php endif ?>
            </td>
            <td>
<?php if (!$module['required'] && !$module['hardDisabled']) : ?>
                <form method="post" action="<?= $h->url('/admin/modules/' . $module['id']) ?>">
                    <?= $h->csrf() ?>
                    <input type="hidden" name="enabled" value="<?= $module['enabled'] ? '0' : '1' ?>">
                    <button type="submit" class="button--secondary"><?= $h->t($module['enabled'] ? 'admin.modules.disable' : 'admin.modules.enable') ?></button>
                </form>
<?php elseif ($module['required']) : ?>
                <span class="muted small"><?= $h->t('admin.modules.required') ?></span>
<?php endif ?>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>

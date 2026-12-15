<?php
/**
 * The fields of an automatic-account rule, for adding and editing.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> $groups
 * @var array{domains: string, group_id: string, priority: string, groups: array<string, string>} $values
 */
?>
    <label class="field">
        <span><?= $h->t('admin.sso.domains') ?></span>
        <input type="text" name="domains" value="<?= $h->e($values['domains']) ?>" required placeholder="example.com, example.no">
        <small class="muted"><?= $h->t('admin.sso.domains_help') ?></small>
    </label>
    <label class="field">
        <span><?= $h->t('admin.sso.entra_group') ?></span>
        <input type="text" name="group_id" value="<?= $h->e($values['group_id']) ?>" placeholder="00000000-0000-0000-0000-000000000000">
        <small class="muted"><?= $h->t('admin.sso.entra_group_help') ?></small>
    </label>
    <label class="field">
        <span><?= $h->t('admin.sso.priority') ?></span>
        <input type="number" name="priority" value="<?= $h->e($values['priority']) ?>" min="0" max="10000">
    </label>
<?php if ($groups !== []) : ?>
    <fieldset class="field">
        <legend><?= $h->t('admin.sso.default_groups') ?></legend>
<?php foreach ($groups as $group) : ?>
        <label class="inline-fields">
            <span><?= $h->e($group['name']) ?></span>
            <select name="groups[<?= $h->e($group['uuid']) ?>]">
                <option value=""><?= $h->t('admin.sso.no_membership') ?></option>
<?php foreach (\Kneppetelt\Groups\GroupRepository::ROLES as $role) : ?>
                <option value="<?= $role ?>"<?= ($values['groups'][$group['uuid']] ?? '') === $role ? ' selected' : '' ?>><?= $h->t('group_role.' . $role) ?></option>
<?php endforeach ?>
            </select>
        </label>
<?php endforeach ?>
    </fieldset>
<?php endif ?>

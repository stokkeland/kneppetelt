<?php
/**
 * One form per group. Field names replace "." with "__" (PHP turns dots in
 * POST names into underscores).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array<string, array<string, array{type: string, min?: int, max?: int, options?: list<string>}>> $groups
 * @var array<string, mixed> $values
 */
?>
<h1><?= $h->t('admin.settings.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/settings']) ?>

<?php foreach ($groups as $group => $settings) : ?>
<section class="card">
    <h2><?= $h->t('settings.group.' . $group) ?></h2>
    <form method="post" action="<?= $h->url('/admin/settings') ?>" class="form" autocomplete="off">
        <?= $h->csrf() ?>
        <input type="hidden" name="group" value="<?= $h->e($group) ?>">
<?php foreach ($settings as $key => $def) :
    $field = str_replace('.', '__', $key);
    $value = $values[$key] ?? null; ?>
<?php if ($def['type'] === 'bool') : ?>
        <label class="choice">
            <input type="checkbox" name="<?= $h->e($field) ?>" value="1"<?= $value ? ' checked' : '' ?>>
            <span><?= $h->t('setting.' . $key) ?></span>
        </label>
        <small class="muted"><?= $h->t('setting.' . $key . '.help') ?></small>
<?php elseif ($def['type'] === 'multi') : ?>
        <fieldset class="field">
            <legend><?= $h->t('setting.' . $key) ?></legend>
<?php foreach ($def['options'] ?? [] as $option) : ?>
            <label class="choice">
                <input type="checkbox" name="<?= $h->e($field) ?>[]" value="<?= $h->e($option) ?>"<?= in_array($option, (array) $value, true) ? ' checked' : '' ?>>
                <span><?= $h->e($option) ?></span>
            </label>
<?php endforeach ?>
            <small class="muted"><?= $h->t('setting.' . $key . '.help') ?></small>
        </fieldset>
<?php else : ?>
        <label class="field">
            <span><?= $h->t('setting.' . $key) ?></span>
<?php if ($def['type'] === 'choice') : ?>
            <select name="<?= $h->e($field) ?>">
<?php foreach ($def['options'] ?? [] as $option) : ?>
                <option value="<?= $h->e($option) ?>"<?= $value === $option ? ' selected' : '' ?>><?= $h->e($option) ?></option>
<?php endforeach ?>
            </select>
<?php elseif ($def['type'] === 'secret') : ?>
            <input type="password" name="<?= $h->e($field) ?>" autocomplete="new-password"
                   placeholder="<?= $h->t($value ? 'settings.secret_set' : 'settings.secret_unset') ?>">
<?php elseif ($def['type'] === 'int') : ?>
            <input type="number" name="<?= $h->e($field) ?>" value="<?= $h->e($value) ?>" min="<?= $h->e($def['min'] ?? '') ?>" max="<?= $h->e($def['max'] ?? '') ?>" required>
<?php else : ?>
            <input type="<?= $def['type'] === 'email' ? 'email' : 'text' ?>" name="<?= $h->e($field) ?>" value="<?= $h->e($value) ?>" maxlength="<?= $h->e($def['max'] ?? 254) ?>">
<?php endif ?>
            <small class="muted"><?= $h->t('setting.' . $key . '.help') ?></small>
        </label>
<?php endif ?>
<?php endforeach ?>
        <button type="submit"><?= $h->t('common.save') ?></button>
    </form>
</section>
<?php endforeach ?>

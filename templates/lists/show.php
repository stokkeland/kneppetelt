<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var array<string, mixed> $list
 * @var list<array{email: string, name: ?string}> $entries
 * @var bool $canEdit
 */
$base = '/app/lists/' . $list['uuid'];
?>
<nav class="crumbs"><a href="<?= $h->url('/app/lists') ?>"><?= $h->t('lists.title') ?></a></nav>
<h1><?= $h->e($list['name']) ?> <span class="muted small">(<?= $h->e(count($entries)) ?>)</span></h1>
<p class="muted"><?= $h->t('lists.who_short') ?> <?= $h->t($canEdit ? 'lists.can_edit' : 'lists.cannot_edit', ['name' => (string) ($list['creator'] ?? '?')]) ?></p>

<?php if ($canEdit) : ?>
<section class="card">
    <h2><?= $h->t('lists.add') ?></h2>
    <form method="post" action="<?= $h->url($base . '/import') ?>" class="form" enctype="multipart/form-data">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('lists.paste') ?></span>
            <textarea name="addresses" rows="4" placeholder="anna@example.com,Anna Berg"></textarea>
        </label>
        <label class="field">
            <span><?= $h->t('lists.csv') ?></span>
            <input type="file" name="csv" accept=".csv,text/csv,text/plain">
            <small class="muted"><?= $h->t('lists.csv_help') ?></small>
        </label>
        <button type="submit"><?= $h->t('lists.import') ?></button>
    </form>
</section>
<?php endif ?>

<table class="table table--compact">
    <tbody>
<?php foreach ($entries as $entry) : ?>
        <tr>
            <td><?= $h->e($entry['email']) ?></td>
            <td><?= $h->e($entry['name'] ?? '') ?></td>
            <td>
<?php if ($canEdit) : ?>
                <form method="post" action="<?= $h->url($base . '/remove') ?>" class="inline-form">
                    <?= $h->csrf() ?><input type="hidden" name="email" value="<?= $h->e($entry['email']) ?>">
                    <button type="submit" class="link-button"><?= $h->t('admin.groups.remove') ?></button>
                </form>
<?php endif ?>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php if ($canEdit) : ?>
<form method="post" action="<?= $h->url($base . '/delete') ?>" data-confirm="<?= $h->t('lists.delete_confirm') ?>">
    <?= $h->csrf() ?>
    <button type="submit" class="button--danger"><?= $h->t('lists.delete') ?></button>
</form>
<?php endif ?>

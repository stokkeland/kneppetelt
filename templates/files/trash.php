<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Files\Space $space
 * @var list<\Kneppetelt\Files\Item> $items
 * @var int $days
 */
?>
<nav class="crumbs"><a href="<?= $h->url('/app/spaces/' . $space->slug) ?>"><?= $h->e($space->name) ?></a> <span aria-hidden="true">/</span> <?= $h->t('files.trash') ?></nav>
<h1><?= $h->t('files.trash') ?></h1>
<p class="muted"><?= $h->t('files.trash_note', ['days' => $days]) ?></p>

<?php if ($items === []) : ?>
<p class="muted"><?= $h->t('files.trash_empty') ?></p>
<?php else : ?>
<table class="table">
    <thead><tr><th><?= $h->t('files.name') ?></th><th class="num"><?= $h->t('files.size') ?></th><th><?= $h->t('files.deleted_at') ?></th><th></th></tr></thead>
    <tbody>
<?php foreach ($items as $item) : ?>
        <tr>
            <td><span class="file-icon" aria-hidden="true"><?= $item->isFolder ? '📁' : '📄' ?></span> <?= $h->e($item->name) ?></td>
            <td class="num nowrap"><?= $item->isFolder ? '' : $h->bytes($item->size) ?></td>
            <td class="nowrap small"><?= $h->datetime($item->deletedAt) ?></td>
            <td>
                <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/restore') ?>">
                    <?= $h->csrf() ?>
                    <button type="submit" class="button--secondary"><?= $h->t('files.restore') ?></button>
                </form>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

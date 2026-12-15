<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{uuid: string, name: string, entries: int, created_by: ?int, creator: ?string}> $lists
 */
?>
<h1><?= $h->t('lists.title') ?></h1>
<p class="muted"><?= $h->t('lists.intro') ?></p>
<p class="muted"><?= $h->t('lists.who') ?></p>
<form method="post" action="<?= $h->url('/app/lists') ?>" class="inline-fields">
    <?= $h->csrf() ?>
    <input type="text" name="name" maxlength="100" required placeholder="<?= $h->t('lists.name') ?>" aria-label="<?= $h->t('lists.name') ?>">
    <button type="submit"><?= $h->t('lists.create') ?></button>
</form>
<?php if ($lists !== []) : ?>
<table class="table">
    <thead><tr><th><?= $h->t('lists.name') ?></th><th><?= $h->t('lists.entries') ?></th><th><?= $h->t('lists.creator') ?></th></tr></thead>
    <tbody>
<?php foreach ($lists as $list) : ?>
        <tr><td><a href="<?= $h->url('/app/lists/' . $list['uuid']) ?>"><?= $h->e($list['name']) ?></a></td><td><?= $h->e($list['entries']) ?></td><td><?= $h->e($list['creator'] ?? '') ?></td></tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

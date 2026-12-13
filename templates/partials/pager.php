<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $path
 * @var array<string, string> $query
 * @var int $page
 * @var int $pages
 */
?>
<?php if ($pages > 1) : ?>
<nav class="pager" aria-label="<?= $h->t('common.pages') ?>">
<?php if ($page > 1) : ?>
    <a href="<?= $h->url($path, array_filter($query) + ['page' => $page - 1]) ?>">&larr; <?= $h->t('common.previous') ?></a>
<?php endif ?>
    <span><?= $h->t('common.page_of', ['page' => $page, 'pages' => $pages]) ?></span>
<?php if ($page < $pages) : ?>
    <a href="<?= $h->url($path, array_filter($query) + ['page' => $page + 1]) ?>"><?= $h->t('common.next') ?> &rarr;</a>
<?php endif ?>
</nav>
<?php endif ?>

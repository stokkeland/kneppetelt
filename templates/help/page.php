<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var array{name: string, title: string, audience: string, section: string, order: int, summary: string, body: string} $page
 * @var string $html rendered from docs/help/ by Kneppetelt\Help\Markdown (already escaped)
 * @var array<string, list<array{name: string, title: string, audience: string, section: string, order: int, summary: string, body: string}>> $sections
 */
?>
<nav class="crumbs"><a href="<?= $h->url('/help') ?>"><?= $h->t('help.title') ?></a> › <?= $h->t('help.section.' . $page['section']) ?></nav>
<div class="help-layout">
    <article class="card help-content">
        <h1><?= $h->e($page['title']) ?></h1>
<?php if ($page['audience'] === 'admin') : ?>
        <p class="badge badge--info"><?= $h->t('help.admin_only') ?></p>
<?php endif ?>
        <?= $html ?>
    </article>
    <aside class="help-sidebar">
<?php foreach ($sections as $section => $pages) : ?>
        <h2><?= $h->t('help.section.' . $section) ?></h2>
        <ul class="plain-list">
<?php foreach ($pages as $entry) : ?>
            <li><a href="<?= $h->url('/help/' . $entry['name']) ?>"<?= $entry['name'] === $page['name'] ? ' aria-current="page"' : '' ?>><?= $h->e($entry['title']) ?></a></li>
<?php endforeach ?>
        </ul>
<?php endforeach ?>
    </aside>
</div>

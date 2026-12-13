<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Users\User|null $currentUser
 * @var array<string, list<array{name: string, title: string, audience: string, section: string, order: int, summary: string, body: string}>> $sections
 */
?>
<h1><?= $h->t('help.title') ?></h1>
<p class="muted"><?= $h->t($currentUser === null ? 'help.intro_public' : 'help.intro') ?></p>
<div class="help-index">
<?php foreach ($sections as $section => $pages) : ?>
    <section class="card">
        <h2><?= $h->t('help.section.' . $section) ?></h2>
        <ul class="help-list">
<?php foreach ($pages as $page) : ?>
            <li>
                <a href="<?= $h->url('/help/' . $page['name']) ?>"><?= $h->e($page['title']) ?></a>
<?php if ($page['summary'] !== '') : ?>
                <span class="muted small"><?= $h->e($page['summary']) ?></span>
<?php endif ?>
            </li>
<?php endforeach ?>
        </ul>
    </section>
<?php endforeach ?>
</div>
<?php if ($currentUser === null) : ?>
<p class="muted small"><?= $h->t('help.sign_in_for_more') ?> <a href="<?= $h->url('/login') ?>"><?= $h->t('login.title') ?></a></p>
<?php endif ?>

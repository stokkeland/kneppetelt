<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{link: \Kneppetelt\Sharing\ShareLink, recipients: int, downloads: int, creator: string, space: string}> $links
 * @var bool $all
 */
?>
<h1><?= $h->t('links.title') ?></h1>
<nav class="tabs">
    <a href="<?= $h->url('/app/links') ?>"<?= $all ? '' : ' aria-current="page"' ?>><?= $h->t('links.mine') ?></a>
    <a href="<?= $h->url('/app/links', ['scope' => 'all']) ?>"<?= $all ? ' aria-current="page"' : '' ?>><?= $h->t('links.all') ?></a>
</nav>
<?php if ($links === []) : ?>
<p class="muted"><?= $h->t('links.empty') ?></p>
<?php else : ?>
<table class="table">
    <thead><tr><th><?= $h->t('share.link_title') ?></th><th><?= $h->t('share.mode') ?></th><th><?= $h->t('links.recipients') ?></th><th><?= $h->t('links.downloads') ?></th><th><?= $h->t('links.state') ?></th><?= $all ? '<th>' . $h->t('links.creator') . '</th>' : '' ?></tr></thead>
    <tbody>
<?php foreach ($links as $row) :
    $link = $row['link'];
    $state = $link->endState(); ?>
        <tr>
            <td><a href="<?= $h->url('/app/links/' . $link->uuid) ?>"><?= $h->e($link->title) ?></a><br><span class="muted small"><?= $h->e($row['space']) ?> · <?= $h->datetime($link->createdAt) ?></span></td>
            <td><?= $h->t('share.mode.' . $link->mode) ?><?= $link->isSensitive() ? ' <span class="badge badge--sensitive">' . $h->t('files.sensitive') . '</span>' : '' ?></td>
            <td><?= $link->mode === 'public' ? '–' : $h->e($row['recipients']) ?></td>
            <td><?= $h->e($row['downloads']) ?></td>
            <td><?= $state === null ? '<span class="badge badge--success">' . $h->t('links.active') . '</span> <span class="muted small">' . $h->t('links.until') . ' ' . $h->datetime($link->expiresAt) . '</span>' : '<span class="badge badge--muted">' . $h->t('links.ended.' . $state) . '</span>' ?></td>
<?php if ($all) : ?>
            <td class="small"><?= $h->e($row['creator']) ?></td>
<?php endif ?>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

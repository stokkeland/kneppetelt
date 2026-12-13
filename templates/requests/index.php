<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{request: \Kneppetelt\Receiving\UploadRequest, files: int, space: string}> $requests
 * @var bool $all
 * @var bool $canCreate
 */
?>
<h1><?= $h->t('requests.title') ?></h1>
<div class="toolbar">
    <nav class="tabs">
        <a href="<?= $h->url('/app/requests') ?>"<?= $all ? '' : ' aria-current="page"' ?>><?= $h->t('links.mine') ?></a>
        <a href="<?= $h->url('/app/requests', ['scope' => 'all']) ?>"<?= $all ? ' aria-current="page"' : '' ?>><?= $h->t('requests.all') ?></a>
    </nav>
<?php if ($canCreate) : ?>
    <a class="button" href="<?= $h->url('/app/requests/new') ?>"><?= $h->t('requests.new') ?></a>
<?php endif ?>
</div>
<?php if (!$canCreate) : ?>
<p class="muted small"><?= $h->t('requests.no_inbox') ?></p>
<?php endif ?>
<?php if ($requests === []) : ?>
<p class="muted"><?= $h->t('requests.empty') ?></p>
<?php else : ?>
<table class="table">
    <thead><tr><th><?= $h->t('share.link_title') ?></th><th><?= $h->t('share.mode') ?></th><th><?= $h->t('requests.files') ?></th><th><?= $h->t('links.state') ?></th></tr></thead>
    <tbody>
<?php foreach ($requests as $row) :
    $r = $row['request'];
    $state = $r->endState(); ?>
        <tr>
            <td><a href="<?= $h->url('/app/requests/' . $r->uuid) ?>"><?= $h->e($r->title) ?></a><br><span class="muted small"><?= $h->e($row['space']) ?> · <?= $h->datetime($r->createdAt) ?></span></td>
            <td><?= $h->t('request.mode.' . $r->mode) ?><?= $r->isSensitive() ? ' <span class="badge badge--sensitive">' . $h->t('files.sensitive') . '</span>' : '' ?></td>
            <td><?= $h->e($row['files']) ?></td>
            <td><?= $state === null ? '<span class="badge badge--success">' . $h->t('requests.open') . '</span> <span class="muted small">' . $h->t('links.until') . ' ' . $h->datetime($r->expiresAt) . '</span>' : '<span class="badge badge--muted">' . $h->t('requests.ended.' . $state) . '</span>' ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

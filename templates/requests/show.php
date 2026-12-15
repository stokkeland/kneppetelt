<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Receiving\UploadRequest $upload
 * @var string|null $publicUrl
 * @var list<array<string, mixed>> $recipients
 * @var list<\Kneppetelt\Files\Item> $files
 * @var \Kneppetelt\Files\Space|null $space
 * @var string|null $folderUrl
 * @var bool $canExtend
 * @var array{defaultDays: int, maxDays: int, perRecipient: ?int} $rules
 */
$base = '/app/requests/' . $upload->uuid;
$state = $upload->endState();
?>
<nav class="crumbs"><a href="<?= $h->url('/app/requests') ?>"><?= $h->t('requests.title') ?></a></nav>
<h1><?= $h->e($upload->title) ?></h1>
<div class="grid">
    <section class="card">
        <dl class="facts">
            <dt><?= $h->t('share.mode') ?></dt><dd><?= $h->t('request.mode.' . $upload->mode) ?><?= $upload->isSensitive() ? ' <span class="badge badge--sensitive">' . $h->t('files.sensitive') . '</span>' : '' ?></dd>
            <dt><?= $h->t('links.state') ?></dt><dd><?= $state === null ? $h->t('requests.open') : $h->t('requests.ended.' . $state) ?></dd>
            <dt><?= $h->t('requests.open_until') ?></dt><dd><?= $h->datetime($upload->expiresAt) ?></dd>
            <dt><?= $h->t('requests.inbox') ?></dt><dd><?= $h->e($space?->name ?? '') ?><?= $folderUrl !== null ? ' · <a href="' . $h->url($folderUrl) . '">' . $h->t('requests.open_folder') . '</a>' : '' ?></dd>
<?php if ($upload->maxFiles !== null) : ?>
            <dt><?= $h->t('requests.max_files') ?></dt><dd><?= $h->e($upload->maxFiles) ?></dd>
<?php endif ?>
<?php if ($upload->extensions !== null) : ?>
            <dt><?= $h->t('requests.extensions') ?></dt><dd><?= $h->e(implode(', ', $upload->extensions)) ?></dd>
<?php endif ?>
        </dl>
<?php if ($publicUrl !== null) : ?>
        <p class="copy-row"><code id="public-url"><?= $h->e($publicUrl) ?></code>
            <button type="button" class="button--secondary" data-copy="#public-url" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('common.copy') ?></button></p>
<?php endif ?>
        <div class="action-list">
<?php if ($canExtend) : ?>
            <form method="post" action="<?= $h->url($base . '/extend') ?>" class="inline-fields">
                <?= $h->csrf() ?>
                <input type="number" name="days" min="1" max="<?= $h->e($rules['maxDays']) ?>" value="<?= $h->e($rules['defaultDays']) ?>" aria-label="<?= $h->t('requests.open_days') ?>">
                <button type="submit" class="button--secondary"><?= $h->t('links.extend') ?></button>
            </form>
<?php endif ?>
<?php if ($state === null) : ?>
            <form method="post" action="<?= $h->url($base . '/close') ?>" data-confirm="<?= $h->t('requests.close_confirm') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--danger"><?= $h->t('requests.close') ?></button>
            </form>
<?php endif ?>
        </div>
<?php if ($recipients !== []) : ?>
        <h2><?= $h->t('links.recipients') ?></h2>
        <ul class="plain-list">
<?php foreach ($recipients as $r) :
    $rid = 'r-' . $r['uuid']; ?>
            <li><?= $h->e($r['email']) ?>
<?php if ($r['url'] !== null) : ?>
                <code id="<?= $h->e($rid) ?>" hidden><?= $h->e($r['url']) ?></code>
                <button type="button" class="link-button" data-copy="#<?= $h->e($rid) ?>" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('links.copy_link') ?></button>
<?php endif ?>
                <span class="muted small"><?= $r['last_access_at'] !== null ? $h->t('links.last_seen') . ' ' . $h->datetime((string) $r['last_access_at']) : '' ?></span>
            </li>
<?php endforeach ?>
        </ul>
<?php endif ?>
    </section>
    <section class="card">
        <h2><?= $h->t('requests.received', ['count' => count($files)]) ?></h2>
<?php if ($files === []) : ?>
        <p class="muted"><?= $h->t('requests.nothing_yet') ?></p>
<?php else : ?>
        <table class="table table--compact">
            <tbody>
<?php foreach ($files as $file) : ?>
                <tr>
                    <td><?= $h->e($file->name) ?><?= $file->scanStatus === 'pending' ? ' <span class="badge badge--info">' . $h->t('files.scan_pending') . '</span>' : '' ?></td>
                    <td class="num nowrap"><?= $h->bytes($file->size) ?></td>
                    <td class="nowrap small"><?= $h->datetime($file->createdAt) ?></td>
                </tr>
<?php endforeach ?>
            </tbody>
        </table>
<?php endif ?>
    </section>
</div>

<?php
/**
 * The page an outside person uses to send files.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Receiving\UploadRequest $upload
 * @var string $token
 * @var string $sender
 * @var list<\Kneppetelt\Files\Item> $mine
 * @var bool $askEmail
 * @var int $chunkBytes
 * @var int $maxBytes
 */
?>
<section class="card landing">
    <p class="muted small"><?= $h->t('requests.asked_by', ['sender' => $sender]) ?>
<?php if ($upload->isSensitive()) : ?>
        <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
    </p>
    <h1><?= $h->e($upload->title) ?></h1>
<?php if ($upload->message !== null) : ?>
    <p class="landing__message"><?= nl2br($h->e($upload->message), false) ?></p>
<?php endif ?>
    <p class="muted small">
        <?= $h->t('requests.open_until') ?> <?= $h->datetime($upload->expiresAt) ?>
<?php if ($upload->extensions !== null) : ?>
        · <?= $h->t('requests.allowed', ['list' => implode(', ', $upload->extensions)]) ?>
<?php endif ?>
<?php if ($upload->maxFileBytes !== null) : ?>
        · <?= $h->t('requests.max_size', ['size' => \Kneppetelt\Files\UploadService::formatBytes($upload->maxFileBytes)]) ?>
<?php endif ?>
    </p>

    <div class="upload-panel" id="upload-panel"
         data-space="" data-parent=""
         data-api="<?= $h->url('/r/' . $token . '/api/uploads') ?>"
         data-max="<?= $h->e($maxBytes) ?>"
         data-msg-too-large="<?= $h->t('upload.error.too_large', ['max' => \Kneppetelt\Files\UploadService::formatBytes($maxBytes)]) ?>"
         data-msg-failed="<?= $h->t('upload.failed') ?>"
         data-msg-done="<?= $h->t('upload.done') ?>">
        <div class="dropzone" id="dropzone">
            <p><?= $h->t('upload.drop_here') ?></p>
            <label class="button">
                <?= $h->t('upload.choose') ?>
                <input type="file" id="upload-input" multiple hidden>
            </label>
        </div>
        <ul class="upload-list" id="upload-list" aria-live="polite"></ul>
        <p class="compliance-note" role="note"><?= $h->t('compliance.outsider') ?></p>
    </div>

<?php if ($mine !== []) : ?>
    <h2><?= $h->t('requests.you_sent', ['count' => count($mine)]) ?></h2>
    <table class="table table--compact">
        <tbody>
<?php foreach ($mine as $item) : ?>
            <tr><td><?= $h->e($item->name) ?></td><td class="num nowrap"><?= $h->bytes($item->size) ?></td></tr>
<?php endforeach ?>
        </tbody>
    </table>
    <form method="post" action="<?= $h->url('/r/' . $token . '/done') ?>" class="form">
        <?= $h->csrf() ?>
<?php if ($askEmail) : ?>
        <label class="field">
            <span><?= $h->t('requests.receipt_email') ?></span>
            <input type="email" name="receipt_email" autocomplete="email">
        </label>
<?php endif ?>
        <button type="submit"><?= $h->t('requests.finish') ?></button>
    </form>
<?php endif ?>
</section>
<script src="<?= $h->asset('assets/js/upload.js') ?>" defer></script>

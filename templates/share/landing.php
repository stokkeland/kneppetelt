<?php
/**
 * What a recipient sees after opening a link (and signing in or confirming, if required).
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Sharing\ShareLink $link
 * @var string $token
 * @var list<\Kneppetelt\Files\Item> $items
 * @var string $sender
 * @var int|null $remaining
 */
?>
<section class="card landing">
    <p class="muted small"><?= $h->t('landing.from', ['sender' => $sender]) ?>
<?php if ($link->isSensitive()) : ?>
        <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
    </p>
    <h1><?= $h->e($link->title) ?></h1>
<?php if ($link->message !== null) : ?>
    <p class="landing__message"><?= nl2br($h->e($link->message), false) ?></p>
<?php endif ?>
    <p class="muted small">
        <?= $h->t('landing.expires') ?> <?= $h->datetime($link->expiresAt) ?>
<?php if ($remaining !== null) : ?>
        · <?= $h->t('landing.remaining', ['count' => $remaining]) ?>
<?php endif ?>
    </p>

<?php if ($items === []) : ?>
    <p class="muted"><?= $h->t('landing.no_files') ?></p>
<?php else : ?>
    <table class="table files">
        <tbody>
<?php foreach ($items as $item) : ?>
            <tr>
                <td><span class="file-icon" aria-hidden="true">📄</span> <?= $h->e($item->name) ?></td>
                <td class="num nowrap"><?= $h->bytes($item->size) ?></td>
                <td class="row-actions">
<?php if ($item->isReleased()) : ?>
                    <a class="button" href="<?= $h->url('/s/' . $token . '/d/' . $item->uuid) ?>"><?= $h->t('landing.download') ?></a>
<?php else : ?>
                    <span class="badge badge--info"><?= $h->t('files.scan_pending') ?></span>
<?php endif ?>
                </td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
</section>

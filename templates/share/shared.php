<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{link: \Kneppetelt\Sharing\ShareLink, recipient: array<string, mixed>, url: ?string}> $entries
 */
?>
<h1><?= $h->t('shared.title') ?></h1>
<?php if ($entries === []) : ?>
<p class="muted"><?= $h->t('shared.empty') ?></p>
<?php else : ?>
<table class="table">
    <thead><tr><th><?= $h->t('share.link_title') ?></th><th><?= $h->t('landing.expires') ?></th><th></th></tr></thead>
    <tbody>
<?php foreach ($entries as $entry) : ?>
        <tr>
            <td><?= $h->e($entry['link']->title) ?>
<?php if ($entry['link']->isSensitive()) : ?>
                <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
            </td>
            <td class="nowrap"><?= $h->datetime($entry['link']->expiresAt) ?></td>
            <td>
<?php if ($entry['url'] !== null) : ?>
                <a class="button" href="<?= $h->e($entry['url']) ?>"><?= $h->t('shared.open') ?></a>
<?php else : ?>
                <span class="muted small"><?= $h->t('shared.use_email') ?></span>
<?php endif ?>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>

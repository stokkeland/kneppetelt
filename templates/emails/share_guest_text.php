<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $sender
 * @var bool $sensitive
 * @var string $title
 * @var string $shareMessage
 * @var list<string> $files
 * @var string $expires
 * @var string $link
 */
?>
<?= $h->text('email.share_guest.intro', ['sender' => $sender]) ?>

<?php if (!$sensitive) : ?>

<?= $title ?>

<?php if ($shareMessage !== '') : ?>

<?= $shareMessage ?>

<?php endif ?>

<?php foreach ($files as $file) : ?>
- <?= $file ?>

<?php endforeach ?>
<?php else : ?>

<?= $h->text('email.share.sensitive_note') ?>

<?php endif ?>

<?= $h->text('email.share_guest.action') ?>: <?= $link ?>


<?= $h->text('email.share.expires', ['time' => $expires]) ?>

<?= $h->text('email.share.private') ?>


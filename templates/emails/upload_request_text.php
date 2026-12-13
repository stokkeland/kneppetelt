<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $sender @var string $title @var string $shareMessage @var string $expires @var string $link @var bool $signIn */
?>
<?= $h->text('email.upload_request.intro', ['sender' => $sender]) ?>


<?= $title ?>

<?php if ($shareMessage !== '') : ?>

<?= $shareMessage ?>

<?php endif ?>

<?= $h->text('email.upload_request.action') ?>: <?= $link ?>

<?php if ($signIn) : ?>
<?= $h->text('email.upload_request.sign_in') ?>

<?php endif ?>

<?= $h->text('email.upload_request.expires', ['time' => $expires]) ?>


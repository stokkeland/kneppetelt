<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $link @var int $minutes */
?>
<?= $h->text('email.password_reset.intro') ?>


<?= $h->text('email.password_reset.button') ?>: <?= $link ?>


<?= $h->text('email.password_reset.expires', ['minutes' => $minutes]) ?>


<?= $h->text('email.password_reset.not_you') ?>


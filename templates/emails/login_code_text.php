<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $code @var int $minutes */
?>
<?= $h->text('email.login_code.intro') ?>


<?= $code ?>


<?= $h->text('email.login_code.expires', ['minutes' => $minutes]) ?>


<?= $h->text('email.login_code.not_you') ?>


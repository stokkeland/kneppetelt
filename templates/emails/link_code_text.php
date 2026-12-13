<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $code @var int $minutes */
?>
<?= $h->text('email.link_code.intro') ?>


<?= $code ?>


<?= $h->text('email.login_code.expires', ['minutes' => $minutes]) ?>


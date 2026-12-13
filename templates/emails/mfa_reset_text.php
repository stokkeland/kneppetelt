<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $productName @var string $by */
?>
<?= $h->text('email.mfa_reset.intro', ['product' => $productName, 'by' => $by]) ?>


<?= $h->text('email.mfa_reset.next') ?>


<?= $h->text('email.mfa_reset.not_you') ?>


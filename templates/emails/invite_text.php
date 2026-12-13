<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $link @var int $hours @var string $productName */
?>
<?= $h->text('email.invite.intro', ['product' => $productName]) ?>


<?= $h->text('email.invite.button') ?>: <?= $link ?>


<?= $h->text('email.invite.expires', ['hours' => $hours]) ?>


<?= $h->text('email.invite.not_expected') ?>


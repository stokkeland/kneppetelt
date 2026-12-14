<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $provider @var string $thumbprint @var string $expires @var int $days */
?>
<?= $h->text('email.sso_certificate_expiring.intro', ['provider' => $provider, 'thumbprint' => $thumbprint, 'expires' => $expires]) ?>


<?= $h->text('email.sso_certificate_expiring.action') ?>


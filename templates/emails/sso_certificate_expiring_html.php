<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $provider @var string $thumbprint @var string $expires @var int $days */
?>
<p><?= $h->t('email.sso_certificate_expiring.intro', ['provider' => $provider, 'thumbprint' => $thumbprint, 'expires' => $expires]) ?></p>
<p><?= $h->t('email.sso_certificate_expiring.action') ?></p>

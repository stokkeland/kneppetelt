<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $productName @var string $by */
?>
<p><?= $h->t('email.mfa_reset.intro', ['product' => $productName, 'by' => $by]) ?></p>
<p><?= $h->t('email.mfa_reset.next') ?></p>
<p style="color:#b42318;"><?= $h->t('email.mfa_reset.not_you') ?></p>

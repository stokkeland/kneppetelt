<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $productName */
?>
<p><?= $h->t('email.password_changed.intro', ['product' => $productName]) ?></p>
<p style="color:#b42318;"><?= $h->t('email.password_changed.not_you') ?></p>

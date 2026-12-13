<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $code @var int $minutes */
?>
<p><?= $h->t('email.login_code.intro') ?></p>
<p style="font-size:30px;font-weight:700;letter-spacing:6px;margin:18px 0;"><?= $h->e($code) ?></p>
<p><?= $h->t('email.login_code.expires', ['minutes' => $minutes]) ?></p>
<p style="color:#5b6474;"><?= $h->t('email.login_code.not_you') ?></p>

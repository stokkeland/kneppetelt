<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $link @var int $minutes */
?>
<p><?= $h->t('email.password_reset.intro') ?></p>
<p style="margin:22px 0;"><a href="<?= $h->e($link) ?>" style="background:#2f5bd3;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;"><?= $h->t('email.password_reset.button') ?></a></p>
<p><?= $h->t('email.password_reset.expires', ['minutes' => $minutes]) ?></p>
<p style="color:#5b6474;font-size:13px;word-break:break-all;"><?= $h->e($link) ?></p>
<p style="color:#5b6474;"><?= $h->t('email.password_reset.not_you') ?></p>

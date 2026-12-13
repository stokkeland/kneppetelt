<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $sender @var string $title @var string $shareMessage @var string $expires @var string $link @var bool $signIn */
?>
<p><?= $h->t('email.upload_request.intro', ['sender' => $sender]) ?></p>
<p style="font-size:18px;font-weight:600;margin:16px 0 8px;"><?= $h->e($title) ?></p>
<?php if ($shareMessage !== '') : ?>
<p style="white-space:pre-line;"><?= $h->e($shareMessage) ?></p>
<?php endif ?>
<p style="margin:22px 0;"><a href="<?= $h->e($link) ?>" style="background:#2f5bd3;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;"><?= $h->t('email.upload_request.action') ?></a></p>
<?php if ($signIn) : ?>
<p><?= $h->t('email.upload_request.sign_in') ?></p>
<?php endif ?>
<p><?= $h->t('email.upload_request.expires', ['time' => $expires]) ?></p>

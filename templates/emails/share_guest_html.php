<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $sender
 * @var bool $sensitive
 * @var string $title
 * @var string $shareMessage
 * @var list<string> $files
 * @var string $expires
 * @var string $link
 */
?>
<p><?= $h->t('email.share_guest.intro', ['sender' => $sender]) ?></p>
<?php if (!$sensitive) : ?>
<p style="font-size:18px;font-weight:600;margin:16px 0 8px;"><?= $h->e($title) ?></p>
<?php if ($shareMessage !== '') : ?>
<p style="white-space:pre-line;"><?= $h->e($shareMessage) ?></p>
<?php endif ?>
<?php if ($files !== []) : ?>
<ul style="padding-left:20px;">
<?php foreach ($files as $file) : ?>
<li><?= $h->e($file) ?></li>
<?php endforeach ?>
</ul>
<?php endif ?>
<?php else : ?>
<p><?= $h->t('email.share.sensitive_note') ?></p>
<?php endif ?>
<p style="margin:22px 0;"><a href="<?= $h->e($link) ?>" style="background:#2f5bd3;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;"><?= $h->t('email.share_guest.action') ?></a></p>
<p><?= $h->t('email.share.expires', ['time' => $expires]) ?></p>
<p style="color:#5b6474;font-size:13px;"><?= $h->t('email.share.private') ?></p>

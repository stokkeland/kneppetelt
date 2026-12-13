<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var int $count @var list<string> $files @var string $link */
?>
<p><?= $h->t('email.files_received.intro', ['count' => $count, 'title' => $title]) ?></p>
<?php if ($files !== []) : ?>
<ul style="padding-left:20px;">
<?php foreach ($files as $file) : ?>
<li><?= $h->e($file) ?></li>
<?php endforeach ?>
</ul>
<?php endif ?>
<p style="margin:22px 0;"><a href="<?= $h->e($link) ?>" style="background:#2f5bd3;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;"><?= $h->t('email.files_received.action') ?></a></p>

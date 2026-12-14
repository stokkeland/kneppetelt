<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{name: string, space: string, expires: string, url: string}> $files
 * @var int $hidden sensitive files, counted but not named
 * @var int $days
 * @var int $count
 */
?>
<p><?= $h->t('email.files_expiring.intro', ['count' => $count, 'days' => $days]) ?></p>
<?php if ($files !== []) : ?>
<table role="presentation" style="border-collapse:collapse;font-size:14px;">
<?php foreach ($files as $file) : ?>
<tr>
<td style="padding:4px 12px 4px 0;"><a href="<?= $h->e($file['url']) ?>"><?= $h->e($file['name']) ?></a></td>
<td style="padding:4px 12px;color:#5b6474;"><?= $h->e($file['space']) ?></td>
<td style="padding:4px 0;"><?= $h->t('email.files_expiring.on', ['date' => $file['expires']]) ?></td>
</tr>
<?php endforeach ?>
</table>
<?php endif ?>
<?php if ($hidden > 0) : ?>
<p><?= $h->t('email.files_expiring.hidden', ['count' => $hidden]) ?></p>
<?php endif ?>
<p style="color:#5b6474;"><?= $h->t('email.files_expiring.keep') ?></p>

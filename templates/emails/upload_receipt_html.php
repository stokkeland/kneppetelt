<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var list<array{name: string, size: int, sha256: string}> $files */
?>
<p><?= $h->t('email.upload_receipt.intro', ['title' => $title]) ?></p>
<table role="presentation" style="border-collapse:collapse;font-size:13px;">
<?php foreach ($files as $file) : ?>
<tr><td style="padding:4px 8px 4px 0;"><?= $h->e($file['name']) ?></td><td style="padding:4px 8px;"><?= $h->bytes($file['size']) ?></td></tr>
<tr><td colspan="2" style="padding:0 0 8px;color:#5b6474;font-family:monospace;font-size:11px;word-break:break-all;">SHA-256: <?= $h->e($file['sha256']) ?></td></tr>
<?php endforeach ?>
</table>
<p style="color:#5b6474;font-size:13px;"><?= $h->t('email.upload_receipt.sha_help') ?></p>

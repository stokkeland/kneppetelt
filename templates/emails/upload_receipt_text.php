<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var list<array{name: string, size: int, sha256: string}> $files */
?>
<?= $h->text('email.upload_receipt.intro', ['title' => $title]) ?>


<?php foreach ($files as $file) : ?>
- <?= $file['name'] ?> (<?= \Kneppetelt\Files\UploadService::formatBytes($file['size']) ?>)
  SHA-256: <?= $file['sha256'] ?>

<?php endforeach ?>

<?= $h->text('email.upload_receipt.sha_help') ?>


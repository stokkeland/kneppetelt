<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<array{name: string, space: string, expires: string, url: string}> $files
 * @var int $hidden sensitive files, counted but not named
 * @var int $days
 * @var int $count
 */
?>
<?= $h->text('email.files_expiring.intro', ['count' => $count, 'days' => $days]) ?>


<?php foreach ($files as $file) : ?>
- <?= $file['name'] ?> (<?= $file['space'] ?>), <?= $h->text('email.files_expiring.on', ['date' => $file['expires']]) ?>

  <?= $file['url'] ?>

<?php endforeach ?>
<?php if ($hidden > 0) : ?>
<?= $h->text('email.files_expiring.hidden', ['count' => $hidden]) ?>

<?php endif ?>

<?= $h->text('email.files_expiring.keep') ?>


<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var int $count @var list<string> $files @var string $link */
?>
<?= $h->text('email.files_received.intro', ['count' => $count, 'title' => $title]) ?>


<?php foreach ($files as $file) : ?>
- <?= $file ?>

<?php endforeach ?>

<?= $link ?>


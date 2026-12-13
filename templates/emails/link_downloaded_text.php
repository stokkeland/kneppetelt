<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var string $fileName @var string $who @var string $link */
?>
<?= $h->text($who === '' ? 'email.link_downloaded.intro_anon' : 'email.link_downloaded.intro', ['file' => $fileName, 'title' => $title, 'who' => $who]) ?>


<?= $link ?>


<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var string $fileName @var string $who @var string $link */
?>
<p><?= $h->t($who === '' ? 'email.link_downloaded.intro_anon' : 'email.link_downloaded.intro', ['file' => $fileName, 'title' => $title, 'who' => $who]) ?></p>
<p><a href="<?= $h->e($link) ?>"><?= $h->t('email.link_ended.view') ?></a></p>

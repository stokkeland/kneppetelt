<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $title @var string $link */
?>
<p><?= $h->t('email.link_ended.intro', ['title' => $title]) ?></p>
<p><a href="<?= $h->e($link) ?>"><?= $h->t('email.link_ended.view') ?></a></p>

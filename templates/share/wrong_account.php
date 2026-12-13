<?php
/** @var \Kneppetelt\Core\ViewHelpers $h */
?>
<section class="card narrow">
    <h1><?= $h->t('landing.wrong_account_title') ?></h1>
    <p><?= $h->t('landing.wrong_account') ?></p>
    <form method="post" action="<?= $h->url('/logout') ?>">
        <?= $h->csrf() ?>
        <button type="submit"><?= $h->t('nav.logout') ?></button>
    </form>
</section>

<?php
/** @var \Kneppetelt\Core\ViewHelpers $h */
?>
<section class="card narrow">
    <h1><?= $h->t('forgot.title') ?></h1>
    <p class="muted"><?= $h->t('forgot.intro') ?></p>
    <form method="post" action="<?= $h->url('/password/forgot') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('login.email') ?></span>
            <input type="email" name="email" autocomplete="username" required autofocus>
        </label>
        <button type="submit"><?= $h->t('forgot.submit') ?></button>
    </form>
    <p class="muted small"><a href="<?= $h->url('/login') ?>"><?= $h->t('forgot.back') ?></a></p>
</section>

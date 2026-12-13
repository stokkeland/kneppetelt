<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $token
 */
?>
<section class="card narrow">
    <h1><?= $h->t('landing.passphrase_title') ?></h1>
    <form method="post" action="<?= $h->url('/s/' . $token . '/unlock') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('share.passphrase') ?></span>
            <input type="password" name="passphrase" required autofocus autocomplete="off">
        </label>
        <button type="submit"><?= $h->t('mfa.submit') ?></button>
    </form>
</section>

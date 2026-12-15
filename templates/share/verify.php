<?php
/**
 * Personal links, for downloads and uploads, that confirm the recipient's address with an emailed code.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $action path of the page, /s/{token} or /r/{token}
 * @var string $email masked
 * @var bool $sent
 */
?>
<section class="card narrow">
    <h1><?= $h->t('landing.verify_title') ?></h1>
    <p><?= $h->t('landing.verify_intro', ['email' => $email]) ?></p>
<?php if ($sent) : ?>
    <form method="post" action="<?= $h->url($action . '/code') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('mfa.code_email') ?></span>
            <input type="text" name="code" inputmode="numeric" maxlength="7" autocomplete="one-time-code" required autofocus>
        </label>
        <button type="submit"><?= $h->t('mfa.submit') ?></button>
    </form>
<?php endif ?>
    <form method="post" action="<?= $h->url($action . '/send-code') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="<?= $sent ? 'link-button' : '' ?>"><?= $h->t($sent ? 'mfa.resend_email' : 'landing.send_code') ?></button>
    </form>
</section>

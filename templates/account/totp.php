<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $qr data: URI of the QR code image
 * @var string $secret base32 secret, grouped for reading
 * @var bool $replacing
 */
?>
<section class="card narrow">
    <h1><?= $h->t('totp.title') ?></h1>
<?php if ($replacing) : ?>
    <div class="alert alert--warning"><?= $h->t('totp.replacing') ?></div>
<?php endif ?>
    <ol class="steps">
        <li><?= $h->t('totp.step_app') ?></li>
        <li><?= $h->t('totp.step_scan') ?></li>
    </ol>
    <p class="qr"><img src="<?= $h->e($qr) ?>" alt="<?= $h->t('totp.qr_alt') ?>" width="220" height="220"></p>
    <p class="muted small"><?= $h->t('totp.manual') ?></p>
    <p class="secret"><code><?= $h->e($secret) ?></code></p>
    <form method="post" action="<?= $h->url('/account/totp') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('totp.step_code') ?></span>
            <input type="text" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required>
        </label>
        <button type="submit"><?= $h->t('totp.confirm') ?></button>
    </form>
    <p class="muted small"><a href="<?= $h->url('/account') ?>"><?= $h->t('common.cancel') ?></a></p>
</section>

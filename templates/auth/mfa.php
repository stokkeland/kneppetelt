<?php
/**
 * Second login step.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<string> $methods available methods: totp, email, recovery
 * @var string $method the method shown
 * @var string $email
 * @var int $rememberDays 0 when devices cannot be remembered
 */
?>
<section class="card narrow">
    <h1><?= $h->t('mfa.title') ?></h1>
    <p class="muted"><?= $h->t('mfa.intro_' . $method, ['email' => $email]) ?></p>
    <form method="post" action="<?= $h->url('/login/mfa') ?>" class="form">
        <?= $h->csrf() ?>
        <input type="hidden" name="method" value="<?= $h->e($method) ?>">
        <label class="field">
            <span><?= $h->t('mfa.code_' . $method) ?></span>
<?php if ($method === 'recovery') : ?>
            <input type="text" name="code" autocomplete="off" spellcheck="false" required autofocus>
<?php else : ?>
            <input type="text" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
<?php endif ?>
        </label>
<?php if ($rememberDays > 0) : ?>
        <label class="choice">
            <input type="checkbox" name="remember" value="1">
            <span><?= $h->t('mfa.remember', ['days' => $rememberDays]) ?></span>
        </label>
        <p class="muted small"><?= $h->t('mfa.remember_help') ?></p>
<?php endif ?>
        <button type="submit"><?= $h->t('mfa.submit') ?></button>
    </form>

    <div class="mfa-alternatives">
<?php if ($method === 'email') : ?>
        <form method="post" action="<?= $h->url('/login/mfa/email') ?>" class="inline-form">
            <?= $h->csrf() ?>
            <button type="submit" class="link-button"><?= $h->t('mfa.resend_email') ?></button>
        </form>
<?php endif ?>
<?php foreach ($methods as $other) : ?>
<?php if ($other !== $method && $other !== 'email') : ?>
        <a href="<?= $h->url('/login/mfa', ['method' => $other]) ?>"><?= $h->t('mfa.use_' . $other) ?></a>
<?php elseif ($other !== $method) : ?>
        <form method="post" action="<?= $h->url('/login/mfa/email') ?>" class="inline-form">
            <?= $h->csrf() ?>
            <button type="submit" class="link-button"><?= $h->t('mfa.use_email') ?></button>
        </form>
<?php endif ?>
<?php endforeach ?>
    </div>
    <p class="muted small"><a href="<?= $h->url('/login') ?>"><?= $h->t('mfa.start_over') ?></a></p>
</section>

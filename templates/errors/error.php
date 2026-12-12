<?php
/**
 * Error page for 403, 404, 405, 500 and 503.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var int $status
 * @var string $titleKey
 * @var string $messageKey
 * @var string|null $debug only set when app.debug is true
 */
?>
<section class="card error-page">
    <p class="error-page__status"><?= $h->e($status) ?></p>
    <h1><?= $h->t($titleKey) ?></h1>
    <p><?= $h->t($messageKey) ?></p>
<?php if ($status !== 503) : ?>
    <p><a class="button" href="<?= $h->url('/') ?>"><?= $h->t('error.back_home') ?></a></p>
<?php endif ?>
<?php if (!empty($debug)) : ?>
    <pre class="debug"><?= $h->e($debug) ?></pre>
<?php endif ?>
</section>

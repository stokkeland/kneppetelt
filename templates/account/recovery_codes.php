<?php
/**
 * Shown once, right after the codes are created.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<string> $codes
 */
?>
<section class="card narrow">
    <h1><?= $h->t('recovery.title') ?></h1>
    <div class="alert alert--warning"><?= $h->t('recovery.warning') ?></div>
    <pre class="recovery-codes" id="recovery-codes"><?php foreach ($codes as $code) : ?><?= $h->e($code) . "\n" ?><?php endforeach ?></pre>
    <div class="button-row">
        <button type="button" data-copy="#recovery-codes" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('common.copy') ?></button>
        <button type="button" data-print><?= $h->t('common.print') ?></button>
        <a class="button button--secondary" href="<?= $h->url('/account') ?>"><?= $h->t('recovery.done') ?></a>
    </div>
</section>

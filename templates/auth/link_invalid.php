<?php
/** @var \Kneppetelt\Core\ViewHelpers $h */
?>
<section class="card narrow">
    <h1><?= $h->t('set_password.invalid_title') ?></h1>
    <p><?= $h->t('set_password.invalid') ?></p>
    <p><a class="button" href="<?= $h->url('/password/forgot') ?>"><?= $h->t('set_password.request_new') ?></a></p>
</section>

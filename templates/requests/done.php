<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var int $count
 */
?>
<section class="card narrow">
    <h1><?= $h->t('requests.done_title') ?></h1>
    <p><?= $h->t('requests.done_text', ['count' => $count]) ?></p>
</section>

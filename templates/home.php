<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $productName
 */
?>
<section class="card hero">
    <h1><?= $h->t('home.title', ['product' => $productName]) ?></h1>
    <p class="lead"><?= $h->t('home.intro') ?></p>
    <p class="muted"><?= $h->t('home.coming_soon') ?></p>
</section>

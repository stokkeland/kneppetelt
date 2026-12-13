<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $spaceName @var int $percent @var string $used @var string $quota */
?>
<?= $h->text('email.quota_warning.intro', ['space' => $spaceName, 'percent' => $percent, 'used' => $used, 'quota' => $quota]) ?>


<?= $h->text('email.quota_warning.action') ?>


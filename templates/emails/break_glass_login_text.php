<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $name @var string $email @var string $ip @var string $time */
?>
<?= $h->text('email.break_glass_login.intro', ['name' => $name, 'email' => $email]) ?>


<?= $h->text('email.break_glass_login.details', ['ip' => $ip, 'time' => $time]) ?>


<?= $h->text('email.break_glass_login.check') ?>


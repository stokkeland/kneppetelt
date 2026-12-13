<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $name @var string $email @var string $ip @var string $time */
?>
<p><?= $h->t('email.break_glass_login.intro', ['name' => $name, 'email' => $email]) ?></p>
<p><?= $h->t('email.break_glass_login.details', ['ip' => $ip, 'time' => $time]) ?></p>
<p><?= $h->t('email.break_glass_login.check') ?></p>

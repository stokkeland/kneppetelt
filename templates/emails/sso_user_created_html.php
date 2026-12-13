<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $name @var string $email @var string $provider @var string $groups @var string $link */
?>
<p><?= $h->t('email.sso_user_created.intro', ['name' => $name, 'email' => $email, 'provider' => $provider]) ?></p>
<?php if ($groups !== '') : ?>
<p><?= $h->t('email.sso_user_created.groups', ['groups' => $groups]) ?></p>
<?php endif ?>
<p style="margin:22px 0;"><a href="<?= $h->e($link) ?>" style="background:#2f5bd3;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;"><?= $h->t('email.sso_user_created.action') ?></a></p>

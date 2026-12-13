<?php
/** @var \Kneppetelt\Core\ViewHelpers $h @var string $name @var string $email @var string $provider @var string $groups @var string $link */
?>
<?= $h->text('email.sso_user_created.intro', ['name' => $name, 'email' => $email, 'provider' => $provider]) ?>

<?php if ($groups !== '') : ?>

<?= $h->text('email.sso_user_created.groups', ['groups' => $groups]) ?>

<?php endif ?>

<?= $link ?>


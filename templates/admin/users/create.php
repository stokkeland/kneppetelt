<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{email: string, display_name: string, type: string} $values
 * @var string|null $error
 */
?>
<h1><?= $h->t('admin.users.new') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/users']) ?>

<section class="card narrow-left">
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error) ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url('/admin/users/new') ?>" class="form">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('account.email') ?></span>
            <input type="email" name="email" value="<?= $h->e($values['email']) ?>" maxlength="254" required autofocus>
        </label>
        <label class="field">
            <span><?= $h->t('account.name') ?></span>
            <input type="text" name="display_name" value="<?= $h->e($values['display_name']) ?>" maxlength="200" required>
        </label>
        <fieldset class="field">
            <legend><?= $h->t('admin.users.type') ?></legend>
<?php foreach (['staff', 'admin'] as $type) : ?>
            <label class="choice">
                <input type="radio" name="type" value="<?= $type ?>"<?= $values['type'] === $type ? ' checked' : '' ?>>
                <span><strong><?= $h->t('user.type.' . $type) ?></strong> <span class="muted">· <?= $h->t('user.type.' . $type . '.help') ?></span></span>
            </label>
<?php endforeach ?>
        </fieldset>
        <p class="muted small"><?= $h->t('admin.users.invite_note') ?></p>
        <button type="submit"><?= $h->t('admin.users.create') ?></button>
    </form>
</section>

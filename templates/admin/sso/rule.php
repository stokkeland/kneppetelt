<?php
/**
 * Edit an automatic-account rule.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{uuid: string, name: string} $provider
 * @var array{uuid: string} $rule
 * @var array{domains: string, group_id: string, priority: string, groups: array<string, string>} $values
 * @var list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> $groups
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
?>
<h1><?= $h->t('admin.sso.edit_rule') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/sso']) ?>

<section class="card">
    <h2><?= $h->e($provider['name']) ?></h2>
<?php if ($error !== null) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url('/admin/sso/' . $provider['uuid'] . '/rules/' . $rule['uuid']) ?>" class="form">
        <?= $h->csrf() ?>
        <?= $partial('partials/sso_rule_fields', ['groups' => $groups, 'values' => $values]) ?>
        <p class="muted small"><?= $h->t('admin.sso.edit_rule_help') ?></p>
        <div class="button-row">
            <button type="submit"><?= $h->t('common.save') ?></button>
            <a class="button button--secondary" href="<?= $h->url('/admin/sso') ?>"><?= $h->t('common.cancel') ?></a>
        </div>
    </form>
</section>

<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array{provider: array{id: int, uuid: string, type: string, name: string, enabled: bool,
 *     settings: array{tenant_id: string, client_id: string, client_secret: string, credential: string,
 *     cert: array{pem: string, key: string, sha1: string, sha256: string, expires: string}|null, next_cert: mixed}},
 *     rules: list<array{id: int, uuid: string, provider_id: int, priority: int, domains: list<string>, group_id: ?string,
 *     default_groups: list<array{group_id: int, role: string}>, enabled: bool}>}> $providers
 * @var array<int, string> $groupNames
 * @var list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> $groups
 * @var string $redirectUri
 * @var list<string> $allowed
 */
?>
<h1><?= $h->t('admin.sso.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/sso']) ?>
<p class="muted"><?= $h->t('admin.sso.intro') ?></p>

<section class="card">
    <h2><?= $h->t('admin.sso.enforcement') ?></h2>
    <p><?= in_array('local', $allowed, true) ? $h->t('admin.sso.local_allowed') : $h->t('admin.sso.local_blocked') ?>
        <a href="<?= $h->url('/admin/settings') ?>"><?= $h->t('admin.sso.change_in_settings') ?></a></p>
    <p class="muted small"><?= $h->t('admin.sso.redirect_uri') ?></p>
    <p class="copy-row"><code id="redirect-uri"><?= $h->e($redirectUri) ?></code>
        <button type="button" class="button--secondary" data-copy="#redirect-uri" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('common.copy') ?></button></p>
</section>

<div class="button-row">
    <a class="button" href="<?= $h->url('/admin/sso/new') ?>"><?= $h->t('admin.sso.new') ?></a>
</div>

<?php if ($providers === []) : ?>
<section class="card">
    <h2><?= $h->t('admin.sso.rules') ?></h2>
    <p><?= $h->t('admin.sso.rules_before_provider') ?></p>
    <p class="muted small"><?= $h->t('admin.sso.staff_only') ?></p>
</section>
<?php endif ?>

<?php foreach ($providers as $entry) :
    $provider = $entry['provider'];
    $base = '/admin/sso/' . $provider['uuid']; ?>
<section class="card">
    <h2>
        <a href="<?= $h->url($base) ?>"><?= $h->e($provider['name']) ?></a>
        <?= $provider['enabled'] ? '<span class="badge badge--success">' . $h->t('admin.sso.enabled') . '</span>' : '<span class="badge badge--muted">' . $h->t('admin.sso.disabled') . '</span>' ?>
    </h2>
    <dl class="facts">
        <dt><?= $h->t('admin.sso.tenant_id') ?></dt><dd><code><?= $h->e($provider['settings']['tenant_id']) ?></code></dd>
        <dt><?= $h->t('admin.sso.client_id') ?></dt><dd><code><?= $h->e($provider['settings']['client_id']) ?></code></dd>
        <dt><?= $h->t('admin.sso.credential') ?></dt>
        <dd><?php if ($provider['settings']['credential'] === 'certificate' && $provider['settings']['cert'] !== null) : ?>
            <?= $h->t('admin.sso.credential_certificate') ?>, <?= $h->t('admin.sso.cert_expires') ?> <?= $h->datetime($provider['settings']['cert']['expires']) ?>
<?php if (strtotime($provider['settings']['cert']['expires'] . ' UTC') < time() + 30 * 86400) : ?>
            <span class="badge badge--warning"><?= $h->t('admin.sso.cert_expiring') ?></span>
<?php endif ?>
<?php else : ?>
            <?= $h->t('admin.sso.credential_secret') ?>
<?php endif ?></dd>
    </dl>

    <h3><?= $h->t('admin.sso.rules') ?></h3>
    <p class="muted small"><?= $h->t('admin.sso.rules_help') ?></p>
<?php if ($entry['rules'] !== []) : ?>
    <table class="table table--compact">
        <thead><tr><th><?= $h->t('admin.sso.priority') ?></th><th><?= $h->t('admin.sso.domains') ?></th><th><?= $h->t('admin.sso.entra_group') ?></th><th><?= $h->t('admin.sso.default_groups') ?></th><th></th></tr></thead>
        <tbody>
<?php foreach ($entry['rules'] as $rule) : ?>
            <tr<?= $rule['enabled'] ? '' : ' class="muted"' ?>>
                <td class="num"><?= $h->e($rule['priority']) ?></td>
                <td><?= $h->e(implode(', ', $rule['domains'])) ?></td>
                <td class="small"><code><?= $h->e($rule['group_id'] ?? '') ?></code></td>
                <td class="small">
<?php foreach ($rule['default_groups'] as $membership) : ?>
                    <?= $h->e($groupNames[$membership['group_id']] ?? '?') ?> (<?= $h->t('group_role.' . $membership['role']) ?>)<br>
<?php endforeach ?>
                </td>
                <td class="nowrap">
                    <form method="post" action="<?= $h->url($base . '/rule-toggle') ?>" class="inline-form">
                        <?= $h->csrf() ?><input type="hidden" name="rule" value="<?= $h->e($rule['uuid']) ?>">
                        <button type="submit" class="link-button"><?= $rule['enabled'] ? $h->t('admin.sso.disable') : $h->t('admin.sso.enable') ?></button>
                    </form>
                    <form method="post" action="<?= $h->url($base . '/rule-delete') ?>" class="inline-form" data-confirm="<?= $h->t('admin.sso.rule_delete_confirm') ?>">
                        <?= $h->csrf() ?><input type="hidden" name="rule" value="<?= $h->e($rule['uuid']) ?>">
                        <button type="submit" class="link-button"><?= $h->t('common.delete') ?></button>
                    </form>
                </td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
    <details>
        <summary><?= $h->t('admin.sso.add_rule') ?></summary>
        <form method="post" action="<?= $h->url($base . '/rules') ?>" class="form">
            <?= $h->csrf() ?>
            <label class="field">
                <span><?= $h->t('admin.sso.domains') ?></span>
                <input type="text" name="domains" required placeholder="example.com, example.no">
                <small class="muted"><?= $h->t('admin.sso.domains_help') ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('admin.sso.entra_group') ?></span>
                <input type="text" name="group_id" placeholder="00000000-0000-0000-0000-000000000000">
                <small class="muted"><?= $h->t('admin.sso.entra_group_help') ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('admin.sso.priority') ?></span>
                <input type="number" name="priority" value="100" min="0" max="10000">
            </label>
<?php if ($groups !== []) : ?>
            <fieldset class="field">
                <legend><?= $h->t('admin.sso.default_groups') ?></legend>
<?php foreach ($groups as $group) : ?>
                <label class="inline-fields">
                    <span><?= $h->e($group['name']) ?></span>
                    <select name="groups[<?= $h->e($group['uuid']) ?>]">
                        <option value=""><?= $h->t('admin.sso.no_membership') ?></option>
<?php foreach (\Kneppetelt\Groups\GroupRepository::ROLES as $role) : ?>
                        <option value="<?= $role ?>"><?= $h->t('group_role.' . $role) ?></option>
<?php endforeach ?>
                    </select>
                </label>
<?php endforeach ?>
            </fieldset>
<?php endif ?>
            <p class="muted small"><?= $h->t('admin.sso.staff_only') ?></p>
            <button type="submit"><?= $h->t('admin.sso.add_rule') ?></button>
        </form>
    </details>
</section>
<?php endforeach ?>

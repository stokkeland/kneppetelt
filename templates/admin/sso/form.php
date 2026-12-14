<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array{uuid: string, name: string, settings: array{credential: string,
 *     cert: array{pem: string, key: string, sha1: string, sha256: string, expires: string}|null,
 *     next_cert: array{pem: string, key: string, sha1: string, sha256: string, expires: string}|null}}|null $provider
 * @var array{name: string, tenant_id: string, client_id: string, enabled: bool, credential: string} $values
 * @var string $redirectUri
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
$action = '/admin/sso/' . ($provider['uuid'] ?? 'new');
?>
<h1><?= $provider === null ? $h->t('admin.sso.new') : $h->e($provider['name']) ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/sso']) ?>

<section class="card narrow-left">
<?php if (!empty($error)) : ?>
    <div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>
    <p class="muted small"><?= $h->t('admin.sso.form_help') ?></p>
    <p class="muted small"><?= $h->t('admin.sso.redirect_uri') ?> <code><?= $h->e($redirectUri) ?></code></p>
    <form method="post" action="<?= $h->url($action) ?>" class="form" autocomplete="off">
        <?= $h->csrf() ?>
        <label class="field">
            <span><?= $h->t('admin.sso.name') ?></span>
            <input type="text" name="name" value="<?= $h->e($values['name']) ?>" maxlength="100" required>
            <small class="muted"><?= $h->t('admin.sso.name_help') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('admin.sso.tenant_id') ?></span>
            <input type="text" name="tenant_id" value="<?= $h->e($values['tenant_id']) ?>" required placeholder="00000000-0000-0000-0000-000000000000">
        </label>
        <label class="field">
            <span><?= $h->t('admin.sso.client_id') ?></span>
            <input type="text" name="client_id" value="<?= $h->e($values['client_id']) ?>" required placeholder="00000000-0000-0000-0000-000000000000">
        </label>
        <fieldset class="field">
            <legend><?= $h->t('admin.sso.credential') ?></legend>
            <label class="choice">
                <input type="radio" name="credential" value="certificate"<?= $values['credential'] === 'certificate' ? ' checked' : '' ?>>
                <span><strong><?= $h->t('admin.sso.credential_certificate') ?></strong><br><span class="muted small"><?= $h->t('admin.sso.credential_certificate_help') ?></span></span>
            </label>
            <label class="choice">
                <input type="radio" name="credential" value="secret"<?= $values['credential'] === 'secret' ? ' checked' : '' ?>>
                <span><strong><?= $h->t('admin.sso.credential_secret') ?></strong><br><span class="muted small"><?= $h->t('admin.sso.credential_secret_help') ?></span></span>
            </label>
        </fieldset>
        <label class="field">
            <span><?= $h->t('admin.sso.client_secret') ?></span>
            <input type="password" name="client_secret" autocomplete="new-password"
                   placeholder="<?= $provider === null || $provider['settings']['credential'] !== 'secret' ? '' : $h->t('settings.secret_set') ?>">
            <small class="muted"><?= $h->t('admin.sso.secret_help') ?></small>
        </label>
        <label class="choice">
            <input type="checkbox" name="enabled" value="1"<?= $values['enabled'] ? ' checked' : '' ?>>
            <span><?= $h->t('admin.sso.enabled') ?></span>
        </label>
        <button type="submit"><?= $h->t('common.save') ?></button>
    </form>
<?php if ($provider !== null && $provider['settings']['credential'] === 'certificate') :
    $cert = $provider['settings']['cert'];
    $next = $provider['settings']['next_cert']; ?>
    <h2><?= $h->t('admin.sso.certificate') ?></h2>
<?php if ($cert !== null) : ?>
    <dl class="facts">
        <dt><?= $h->t('admin.sso.thumbprint') ?></dt><dd><code><?= $h->e(\Kneppetelt\Auth\Sso\Certificates::thumbprint($cert['sha1'])) ?></code></dd>
        <dt><?= $h->t('admin.sso.cert_expires') ?></dt><dd><?= $h->datetime($cert['expires']) ?><?= strtotime($cert['expires'] . ' UTC') < time() + 30 * 86400 ? ' <span class="badge badge--warning">' . $h->t('admin.sso.cert_expiring') . '</span>' : '' ?></dd>
    </dl>
    <p><a class="button" href="<?= $h->url($action . '/certificate/current') ?>"><?= $h->t('admin.sso.cert_download') ?></a></p>
    <p class="muted small"><?= $h->t('admin.sso.cert_upload_help') ?></p>
<?php endif ?>
<?php if ($next !== null) : ?>
    <div class="alert alert--info">
        <p><strong><?= $h->t('admin.sso.cert_next') ?></strong> <code><?= $h->e(\Kneppetelt\Auth\Sso\Certificates::thumbprint($next['sha1'])) ?></code>
            · <?= $h->t('admin.sso.cert_expires') ?> <?= $h->datetime($next['expires']) ?></p>
        <p><?= $h->t('admin.sso.cert_next_help') ?></p>
        <div class="button-row">
            <a class="button button--secondary" href="<?= $h->url($action . '/certificate/next') ?>"><?= $h->t('admin.sso.cert_download') ?></a>
            <form method="post" action="<?= $h->url($action . '/certificate-activate') ?>" data-confirm="<?= $h->t('admin.sso.cert_activate_confirm') ?>">
                <?= $h->csrf() ?><button type="submit"><?= $h->t('admin.sso.cert_activate') ?></button>
            </form>
            <form method="post" action="<?= $h->url($action . '/certificate-discard') ?>">
                <?= $h->csrf() ?><button type="submit" class="button--secondary"><?= $h->t('admin.sso.cert_discard') ?></button>
            </form>
        </div>
    </div>
<?php else : ?>
    <form method="post" action="<?= $h->url($action . '/certificate-new') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="button--secondary"><?= $h->t('admin.sso.cert_new') ?></button>
    </form>
    <p class="muted small"><?= $h->t('admin.sso.cert_new_help') ?></p>
<?php endif ?>
<?php endif ?>
<?php if ($provider !== null) : ?>
    <form method="post" action="<?= $h->url($action . '/delete') ?>" data-confirm="<?= $h->t('admin.sso.delete_confirm') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="button--danger"><?= $h->t('admin.sso.delete') ?></button>
    </form>
<?php endif ?>
</section>

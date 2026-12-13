<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var \Kneppetelt\Sharing\ShareLink $link
 * @var string|null $publicUrl
 * @var list<\Kneppetelt\Files\Item> $items
 * @var list<array<string, mixed>> $recipients
 * @var list<array<string, mixed>> $log
 * @var \Kneppetelt\Files\Space|null $space
 * @var array{defaultDays: int, maxDays: int, perRecipient: ?int} $rules
 */
$base = '/app/links/' . $link->uuid;
$state = $link->endState();
?>
<nav class="crumbs"><a href="<?= $h->url('/app/links') ?>"><?= $h->t('links.title') ?></a></nav>
<h1><?= $h->e($link->title) ?></h1>

<div class="grid">
    <section class="card">
        <dl class="facts">
            <dt><?= $h->t('share.mode') ?></dt><dd><?= $h->t('share.mode.' . $link->mode) ?><?= $link->isSensitive() ? ' <span class="badge badge--sensitive">' . $h->t('files.sensitive') . '</span>' : '' ?></dd>
            <dt><?= $h->t('links.state') ?></dt><dd><?= $state === null ? $h->t('links.active') : $h->t('links.ended.' . $state) ?></dd>
            <dt><?= $h->t('landing.expires') ?></dt><dd><?= $h->datetime($link->expiresAt) ?></dd>
            <dt><?= $h->t('admin.spaces.title') ?></dt><dd><?= $h->e($space?->name ?? '') ?></dd>
<?php if ($link->maxTotal !== null) : ?>
            <dt><?= $h->t('share.max_total') ?></dt><dd><?= $h->e($link->maxTotal) ?></dd>
<?php endif ?>
<?php if ($link->maxPerRecipient !== null) : ?>
            <dt><?= $h->t('share.max_per_recipient') ?></dt><dd><?= $h->e($link->maxPerRecipient) ?></dd>
<?php endif ?>
<?php if ($link->maxPerWindow !== null) : ?>
            <dt><?= $h->t('share.max_per_window') ?></dt><dd><?= $h->e($link->maxPerWindow) ?> / <?= $h->e((int) ($link->windowSeconds / 3600)) ?> <?= $h->t('share.hours') ?></dd>
<?php endif ?>
        </dl>
<?php if ($publicUrl !== null) : ?>
        <p class="copy-row"><code id="public-url"><?= $h->e($publicUrl) ?></code>
            <button type="button" class="button--secondary" data-copy="#public-url" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('common.copy') ?></button></p>
<?php endif ?>
        <h2><?= $h->t('share.files', ['count' => count($items)]) ?></h2>
        <ul class="plain-list">
<?php foreach ($items as $item) : ?>
            <li>📄 <?= $h->e($item->name) ?> <span class="muted small"><?= $h->bytes($item->size) ?></span></li>
<?php endforeach ?>
        </ul>
        <div class="action-list">
            <form method="post" action="<?= $h->url($base . '/extend') ?>" class="inline-fields">
                <?= $h->csrf() ?>
                <input type="number" name="days" min="1" max="<?= $h->e($rules['maxDays']) ?>" value="<?= $h->e($rules['defaultDays']) ?>" aria-label="<?= $h->t('share.expires_days') ?>">
                <button type="submit" class="button--secondary"><?= $h->t('links.extend') ?></button>
            </form>
<?php if ($state === null) : ?>
            <form method="post" action="<?= $h->url($base . '/revoke') ?>" data-confirm="<?= $h->t('links.revoke_confirm') ?>">
                <?= $h->csrf() ?>
                <button type="submit" class="button--danger"><?= $h->t('links.revoke') ?></button>
            </form>
<?php endif ?>
        </div>
    </section>

<?php if ($recipients !== []) : ?>
    <section class="card">
        <h2><?= $h->t('links.recipients') ?></h2>
        <table class="table table--compact">
            <tbody>
<?php foreach ($recipients as $r) :
    $rid = 'r-' . $r['uuid']; ?>
                <tr>
                    <td><?= $h->e($r['email']) ?><br><span class="muted small"><?= $h->t('links.downloaded_times', ['count' => (int) $r['download_count']]) ?><?= $r['last_access_at'] !== null ? ' · ' . $h->t('links.last_seen') . ' ' . $h->datetime((string) $r['last_access_at']) : '' ?><?= $r['revoked_at'] !== null ? ' · ' . $h->t('links.revoked') : '' ?></span></td>
                    <td class="nowrap">
<?php if ($r['url'] !== null && $r['revoked_at'] === null) : ?>
                        <code id="<?= $h->e($rid) ?>" hidden><?= $h->e($r['url']) ?></code>
                        <button type="button" class="link-button" data-copy="#<?= $h->e($rid) ?>" data-copied="<?= $h->t('common.copied') ?>"><?= $h->t('links.copy_link') ?></button>
<?php endif ?>
<?php if ($state === null) : ?>
                        <form method="post" action="<?= $h->url($base . '/resend') ?>" class="inline-form">
                            <?= $h->csrf() ?><input type="hidden" name="recipient" value="<?= $h->e($r['uuid']) ?>">
                            <button type="submit" class="link-button"><?= $h->t('links.resend') ?></button>
                        </form>
<?php if ($r['revoked_at'] === null) : ?>
                        <form method="post" action="<?= $h->url($base . '/revoke-recipient') ?>" class="inline-form" data-confirm="<?= $h->t('links.revoke_recipient_confirm') ?>">
                            <?= $h->csrf() ?><input type="hidden" name="recipient" value="<?= $h->e($r['uuid']) ?>">
                            <button type="submit" class="link-button"><?= $h->t('links.revoke') ?></button>
                        </form>
<?php endif ?>
<?php endif ?>
                    </td>
                </tr>
<?php endforeach ?>
            </tbody>
        </table>
    </section>
<?php endif ?>
</div>

<section class="card">
    <h2><?= $h->t('links.access_log') ?></h2>
<?php if ($log === []) : ?>
    <p class="muted"><?= $h->t('links.no_access') ?></p>
<?php else : ?>
    <table class="table table--compact">
        <thead><tr><th><?= $h->t('admin.audit.time') ?></th><th><?= $h->t('links.who') ?></th><th><?= $h->t('links.what') ?></th><th>IP</th></tr></thead>
        <tbody>
<?php foreach ($log as $e) : ?>
            <tr>
                <td class="nowrap"><?= $h->datetime((string) $e['created_at']) ?></td>
                <td><?= $h->e($e['email'] ?? $h->text('links.anonymous')) ?></td>
                <td><?= $h->t('links.event.' . $e['kind'] . '.' . $e['status']) ?> <?= $h->e($e['item_name'] ?? '') ?></td>
                <td class="small"><?= $h->e($e['ip'] ?? '') ?></td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
</section>

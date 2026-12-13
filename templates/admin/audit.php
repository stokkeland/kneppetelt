<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var array{action: string, actor: string, subject: string, from: string, to: string} $filters
 * @var int $page
 * @var int $pages
 * @var array{rows: int, ok: bool, problem: ?string, at: string}|null $verify
 */
?>
<h1><?= $h->t('admin.audit.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/audit']) ?>

<?php if (is_array($verify)) : ?>
<div class="alert alert--<?= $verify['ok'] ? 'success' : 'error' ?>">
    <?= $verify['ok']
        ? $h->t('admin.audit.verify_ok', ['rows' => $verify['rows'], 'time' => substr($verify['at'], 0, 16)])
        : $h->t('admin.audit.verify_failed', ['problem' => (string) $verify['problem']]) ?>
</div>
<?php endif ?>

<div class="toolbar">
    <form method="get" action="<?= $h->url('/admin/audit') ?>" class="filters">
        <input type="text" name="action" value="<?= $h->e($filters['action']) ?>" placeholder="<?= $h->t('admin.audit.action_prefix') ?>" aria-label="<?= $h->t('admin.audit.action') ?>">
        <input type="text" name="actor" value="<?= $h->e($filters['actor']) ?>" placeholder="<?= $h->t('admin.audit.actor') ?>" aria-label="<?= $h->t('admin.audit.actor') ?>">
        <input type="text" name="subject" value="<?= $h->e($filters['subject']) ?>" placeholder="<?= $h->t('admin.audit.subject_id') ?>" aria-label="<?= $h->t('admin.audit.subject_id') ?>">
        <input type="date" name="from" value="<?= $h->e($filters['from']) ?>" aria-label="<?= $h->t('admin.audit.from') ?>">
        <input type="date" name="to" value="<?= $h->e($filters['to']) ?>" aria-label="<?= $h->t('admin.audit.to') ?>">
        <button type="submit" class="button--secondary"><?= $h->t('common.filter') ?></button>
    </form>
    <div class="button-row">
        <a class="button button--secondary" href="<?= $h->url('/admin/audit/export', array_filter($filters)) ?>"><?= $h->t('admin.audit.export') ?></a>
        <form method="post" action="<?= $h->url('/admin/audit/verify') ?>">
            <?= $h->csrf() ?>
            <button type="submit" class="button--secondary"><?= $h->t('admin.audit.verify') ?></button>
        </form>
    </div>
</div>

<p class="muted small"><?= $h->t('admin.audit.count', ['count' => $total]) ?></p>
<table class="table table--compact">
    <thead>
        <tr><th><?= $h->t('admin.audit.time') ?></th><th><?= $h->t('admin.audit.actor') ?></th><th><?= $h->t('admin.audit.action') ?></th><th><?= $h->t('admin.audit.subject') ?></th><th><?= $h->t('admin.audit.details') ?></th><th>IP</th></tr>
    </thead>
    <tbody>
<?php foreach ($rows as $row) : ?>
        <tr>
            <td class="nowrap"><?= $h->e(substr((string) $row['occurred_at'], 0, 19)) ?></td>
            <td><?= $h->e($row['actor_label'] ?? '') ?> <span class="muted small">(<?= $h->e($row['actor_type']) ?>)</span></td>
            <td><code><?= $h->e($row['action']) ?></code></td>
            <td class="small">
<?php if ($row['subject_id'] !== null) : ?>
                <a href="<?= $h->url('/admin/audit', ['subject' => (string) $row['subject_id']]) ?>"><?= $h->e($row['subject_type']) ?></a>
<?php endif ?>
            </td>
            <td class="small"><code class="details"><?= $h->e($row['details'] === '{}' ? '' : $row['details']) ?></code></td>
            <td class="small nowrap"><?= $h->e($row['ip'] ?? '') ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?= $partial('partials/pager', ['path' => '/admin/audit', 'query' => $filters, 'page' => $page, 'pages' => $pages]) ?>

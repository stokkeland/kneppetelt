<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var array<string, int> $counts
 * @var int $mailPending
 * @var int $mailFailed
 * @var string $mailDriver
 * @var list<array<string, mixed>> $cron
 * @var string $version
 */
?>
<h1><?= $h->t('admin.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '']) ?>

<div class="stats">
    <a class="stat" href="<?= $h->url('/admin/users', ['type' => 'admin']) ?>">
        <span class="stat__value"><?= $h->e($counts['admin']) ?></span><span class="stat__label"><?= $h->t('user.type.admin') ?></span>
    </a>
    <a class="stat" href="<?= $h->url('/admin/users', ['type' => 'staff']) ?>">
        <span class="stat__value"><?= $h->e($counts['staff']) ?></span><span class="stat__label"><?= $h->t('user.type.staff') ?></span>
    </a>
    <a class="stat" href="<?= $h->url('/admin/mail') ?>">
        <span class="stat__value"><?= $h->e($mailPending) ?></span><span class="stat__label"><?= $h->t('admin.mail.pending') ?></span>
    </a>
    <a class="stat<?= $mailFailed > 0 ? ' stat--warning' : '' ?>" href="<?= $h->url('/admin/mail') ?>">
        <span class="stat__value"><?= $h->e($mailFailed) ?></span><span class="stat__label"><?= $h->t('admin.mail.failed_week') ?></span>
    </a>
</div>

<?php if ($mailDriver === 'log') : ?>
<div class="alert alert--warning"><?= $h->t('admin.mail.log_driver_warning') ?></div>
<?php endif ?>

<section class="card">
    <h2><?= $h->t('admin.cron.title') ?></h2>
<?php if ($cron === []) : ?>
    <div class="alert alert--warning"><?= $h->t('admin.cron.never') ?></div>
    <p><code>* * * * * www-data php <?= $h->e(KNEPPETELT_ROOT) ?>/bin/kneppetelt cron</code></p>
<?php else : ?>
    <table class="table">
        <thead><tr><th><?= $h->t('admin.cron.task') ?></th><th><?= $h->t('admin.cron.last_run') ?></th><th><?= $h->t('admin.cron.status') ?></th><th><?= $h->t('admin.cron.message') ?></th></tr></thead>
        <tbody>
<?php foreach ($cron as $task) : ?>
            <tr>
                <td><code><?= $h->e($task['task']) ?></code></td>
                <td><?= $h->datetime($task['last_finished_at'] ?? null) ?></td>
                <td><span class="badge badge--<?= $task['last_status'] === 'ok' ? 'success' : 'danger' ?>"><?= $h->e($task['last_status'] ?? '') ?></span></td>
                <td class="muted"><?= $h->e($task['last_message'] ?? '') ?></td>
            </tr>
<?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
</section>
<p class="muted small"><?= $h->t('admin.version', ['version' => $version]) ?></p>

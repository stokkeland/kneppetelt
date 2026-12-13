<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var list<array<string, mixed>> $rows
 * @var string $driver
 * @var string $from
 */
?>
<h1><?= $h->t('admin.mail.title') ?></h1>
<?= $partial('partials/admin_nav', ['active' => '/mail']) ?>

<section class="card">
    <dl class="facts">
        <dt><?= $h->t('setting.mail.driver') ?></dt><dd><code><?= $h->e($driver) ?></code></dd>
        <dt><?= $h->t('setting.mail.from_email') ?></dt><dd><?= $from === '' ? '<span class="badge badge--danger">' . $h->t('admin.mail.from_missing') . '</span>' : $h->e($from) ?></dd>
    </dl>
<?php if ($driver === 'log') : ?>
    <div class="alert alert--warning"><?= $h->t('admin.mail.log_driver_warning') ?></div>
<?php endif ?>
    <form method="post" action="<?= $h->url('/admin/mail/test') ?>">
        <?= $h->csrf() ?>
        <button type="submit" class="button--secondary"><?= $h->t('admin.mail.send_test') ?></button>
    </form>
</section>

<h2><?= $h->t('admin.mail.recent') ?></h2>
<table class="table table--compact">
    <thead><tr><th><?= $h->t('admin.audit.time') ?></th><th><?= $h->t('admin.mail.to') ?></th><th><?= $h->t('admin.mail.subject') ?></th><th><?= $h->t('admin.users.status') ?></th><th><?= $h->t('admin.mail.attempts') ?></th><th><?= $h->t('admin.mail.error') ?></th></tr></thead>
    <tbody>
<?php foreach ($rows as $row) : ?>
        <tr>
            <td class="nowrap"><?= $h->e(substr((string) $row['created_at'], 0, 16)) ?></td>
            <td><?= $h->e($row['to_email']) ?></td>
            <td><?= $h->e($row['subject']) ?></td>
            <td><span class="badge badge--<?= ['sent' => 'success', 'failed' => 'danger', 'pending' => 'info', 'sending' => 'info'][$row['status']] ?? 'muted' ?>"><?= $h->e($row['status']) ?></span></td>
            <td><?= $h->e($row['attempts']) ?></td>
            <td class="small muted"><?= $h->e($row['last_error'] ?? '') ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>

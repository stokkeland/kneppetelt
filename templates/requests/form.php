<?php
/**
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<\Kneppetelt\Files\Space> $inboxes
 * @var list<string> $modes
 * @var array<string, string> $input
 * @var array{defaultDays: int, maxDays: int, perRecipient: ?int} $standardRules
 * @var array{defaultDays: int, maxDays: int, perRecipient: ?int} $sensitiveRules
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
$v = static fn (string $k): string => (string) ($input[$k] ?? '');
?>
<h1><?= $h->t('requests.new') ?></h1>
<?php if (!empty($error)) : ?>
<div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>
<?php if ($inboxes === []) : ?>
<p class="muted"><?= $h->t('requests.no_inbox') ?></p>
<?php else : ?>
<form method="post" action="<?= $h->url('/app/requests/new') ?>" class="form share-form" data-mode-form>
    <?= $h->csrf() ?>
    <section class="card">
        <label class="field">
            <span><?= $h->t('requests.inbox') ?></span>
            <select name="space" required>
<?php foreach ($inboxes as $inbox) : ?>
                <option value="<?= $h->e($inbox->uuid) ?>"<?= $v('space') === $inbox->uuid ? ' selected' : '' ?>><?= $h->e($inbox->name) ?><?= $inbox->isSensitive() ? ' (' . $h->t('files.sensitive') . ')' : '' ?></option>
<?php endforeach ?>
            </select>
            <small class="muted"><?= $h->t('requests.inbox_help') ?></small>
        </label>
        <p class="compliance-note" role="note"><?= $h->t('compliance.requests') ?> <a href="<?= $h->url('/help/requesting-files') ?>"><?= $h->t('compliance.more_requests') ?></a></p>
        <fieldset class="field">
            <legend><?= $h->t('requests.who') ?></legend>
<?php foreach ($modes as $option) : ?>
            <label class="choice">
                <input type="radio" name="mode" value="<?= $option ?>"<?= $v('mode') === $option ? ' checked' : '' ?>>
                <span><strong><?= $h->t('request.mode.' . $option) ?></strong><br><span class="muted small"><?= $h->t('request.mode.' . $option . '.help') ?></span></span>
            </label>
<?php endforeach ?>
        </fieldset>
        <div class="mode-section" data-mode-section="guest">
            <label class="field">
                <span><?= $h->t('share.users') ?></span>
                <textarea name="users" rows="2" data-suggest="<?= $h->url('/app/suggest', ['for' => 'accounts']) ?>"><?= $h->e($v('users')) ?></textarea>
            </label>
        </div>
        <div class="mode-section" data-mode-section="token">
            <label class="field">
                <span><?= $h->t('share.emails') ?></span>
                <textarea name="emails" rows="2" data-suggest="<?= $h->url('/app/suggest', ['for' => 'emails']) ?>"><?= $h->e($v('emails')) ?></textarea>
            </label>
            <label class="choice"><input type="checkbox" name="verify_email" value="1"<?= $v('verify_email') === '1' ? ' checked' : '' ?>>
                <span><?= $h->t('requests.verify_email') ?></span></label>
        </div>
    </section>
    <section class="card">
        <label class="field">
            <span><?= $h->t('share.link_title') ?></span>
            <input type="text" name="title" value="<?= $h->e($v('title')) ?>" maxlength="200" required placeholder="<?= $h->t('requests.title_placeholder') ?>">
            <small class="muted"><?= $h->t('requests.title_help') ?></small>
        </label>
        <label class="field">
            <span><?= $h->t('share.message') ?></span>
            <textarea name="message" rows="3" maxlength="5000"><?= $h->e($v('message')) ?></textarea>
        </label>
        <div class="grid grid--tight">
            <label class="field">
                <span><?= $h->t('requests.open_days') ?></span>
                <input type="number" name="expires_days" min="1" max="<?= $h->e($standardRules['maxDays']) ?>" value="<?= $h->e($v('expires_days')) ?>" placeholder="<?= $h->e($standardRules['defaultDays']) ?>">
                <small class="muted"><?= $h->t('requests.days_help', ['std' => $standardRules['maxDays'], 'sens' => $sensitiveRules['maxDays']]) ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('requests.max_files') ?></span>
                <input type="number" name="max_files" min="1" value="<?= $h->e($v('max_files')) ?>">
            </label>
            <label class="field">
                <span><?= $h->t('requests.max_file_mb') ?></span>
                <input type="number" name="max_file_mb" min="1" value="<?= $h->e($v('max_file_mb')) ?>">
            </label>
            <label class="field">
                <span><?= $h->t('requests.max_total_mb') ?></span>
                <input type="number" name="max_total_mb" min="1" value="<?= $h->e($v('max_total_mb')) ?>">
            </label>
        </div>
        <p class="muted small"><?= $h->t('requests.limits_help') ?></p>
        <label class="field">
            <span><?= $h->t('requests.extensions') ?></span>
            <input type="text" name="extensions" value="<?= $h->e($v('extensions')) ?>" placeholder="pdf, docx, xlsx, jpg">
            <small class="muted"><?= $h->t('requests.extensions_help') ?></small>
        </label>
    </section>
    <button type="submit"><?= $h->t('requests.create') ?></button>
</form>
<?php endif ?>
<script src="<?= $h->asset('assets/js/suggest.js') ?>" defer></script>

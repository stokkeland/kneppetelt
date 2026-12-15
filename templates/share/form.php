<?php
/**
 * Create a share link for the picked files.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var list<\Kneppetelt\Files\Item> $items
 * @var \Kneppetelt\Files\Space|null $space
 * @var bool $sensitive
 * @var array{defaultDays: int, maxDays: int, perRecipient: ?int} $rules
 * @var array{guests: list<array{email: string, name: ?string}>, lists: list<array{uuid: string, name: string, members: int}>} $pickable
 * @var list<array{uuid: string, name: string, entries: int, created_by: ?int}> $recipientLists
 * @var array<string, mixed> $input
 * @var string|null $error
 * @var array<string, string|int> $errorParams
 */
$v = static fn (string $k): string => is_scalar($input[$k] ?? null) ? (string) $input[$k] : '';
$mode = $v('mode');
?>
<h1><?= $h->t('share.title') ?></h1>

<?php if (!empty($error)) : ?>
<div class="alert alert--error" role="alert"><?= $h->t($error, $errorParams) ?></div>
<?php endif ?>

<form method="post" action="<?= $h->url('/app/share') ?>" class="form share-form" data-mode-form>
    <?= $h->csrf() ?>
    <section class="card">
        <h2><?= $h->t('share.files', ['count' => count($items)]) ?></h2>
<?php if ($sensitive) : ?>
        <div class="alert alert--warning"><?= $h->t('share.sensitive_note', ['days' => $rules['maxDays'], 'downloads' => (string) $rules['perRecipient']]) ?></div>
<?php endif ?>
        <p class="compliance-note" role="note"><?= $h->t('compliance.staff') ?> <a href="<?= $h->url('/help/sensitive-files') ?>"><?= $h->t('compliance.more') ?></a></p>
        <ul class="plain-list">
<?php foreach ($items as $item) : ?>
            <li>
                <input type="hidden" name="items[]" value="<?= $h->e($item->uuid) ?>">
                📄 <?= $h->e($item->name) ?> <span class="muted small"><?= $h->bytes($item->size) ?></span>
            </li>
<?php endforeach ?>
        </ul>
    </section>

    <section class="card">
        <h2><?= $h->t('share.who') ?></h2>
        <fieldset class="field">
            <legend class="visually-hidden"><?= $h->t('share.mode') ?></legend>
<?php foreach ($sensitive ? ['guest'] : ['guest', 'token', 'public'] as $option) : ?>
            <label class="choice">
                <input type="radio" name="mode" value="<?= $option ?>"<?= $mode === $option ? ' checked' : '' ?>>
                <span><strong><?= $h->t('share.mode.' . $option) ?></strong><?= $option === 'public' ? ' ' . $h->t('share.not_recommended') : '' ?><br><span class="muted small"><?= $h->t('share.mode.' . $option . '.help') ?></span></span>
            </label>
<?php endforeach ?>
        </fieldset>

        <div class="mode-section" data-mode-section="guest">
            <label class="field">
                <span><?= $h->t('share.users') ?></span>
                <textarea name="users" rows="3" data-suggest="<?= $h->url('/app/suggest', ['for' => 'accounts']) ?>" placeholder="name@client.example"><?= $h->e($v('users')) ?></textarea>
                <small class="muted"><?= $h->t('share.users_help') ?></small>
            </label>
<?php if ($pickable['guests'] !== []) : ?>
            <details>
                <summary class="small"><?= $h->t('share.known_guests', ['count' => count($pickable['guests'])]) ?></summary>
                <p class="small muted guest-pick">
<?php foreach ($pickable['guests'] as $guest) : ?>
                    <code><?= $h->e($guest['email']) ?></code><?= $guest['name'] !== null ? ' (' . $h->e($guest['name']) . ')' : '' ?><br>
<?php endforeach ?>
                </p>
            </details>
<?php endif ?>
<?php if ($pickable['lists'] !== []) : ?>
            <fieldset class="field">
                <legend><?= $h->t('share.guest_lists') ?></legend>
                <small class="muted"><?= $h->t('share.guest_lists_help') ?></small>
<?php foreach ($pickable['lists'] as $list) : ?>
                <label class="choice"><input type="checkbox" name="guest_lists[]" value="<?= $h->e($list['uuid']) ?>"
                    <?= in_array($list['uuid'], (array) ($input['guest_lists'] ?? []), true) ? 'checked' : '' ?>>
                    <span><?= $h->e($list['name']) ?> <span class="muted small">(<?= $h->e($list['members']) ?>)</span></span></label>
<?php endforeach ?>
            </fieldset>
<?php endif ?>
        </div>

<?php if (!$sensitive) : ?>
        <div class="mode-section" data-mode-section="token">
            <label class="field">
                <span><?= $h->t('share.emails') ?></span>
                <textarea name="emails" rows="3" data-suggest="<?= $h->url('/app/suggest', ['for' => 'emails']) ?>" placeholder="anna@example.com, bob@example.org"><?= $h->e($v('emails')) ?></textarea>
            </label>
<?php if ($recipientLists !== []) : ?>
            <label class="field">
                <span><?= $h->t('share.recipient_list') ?></span>
                <select name="recipient_list">
                    <option value=""><?= $h->t('share.no_list') ?></option>
<?php foreach ($recipientLists as $list) : ?>
                    <option value="<?= $h->e($list['uuid']) ?>"<?= $v('recipient_list') === $list['uuid'] ? ' selected' : '' ?>><?= $h->e($list['name']) ?> (<?= $h->e($list['entries']) ?>)</option>
<?php endforeach ?>
                </select>
                <small class="muted"><?= $h->t('share.recipient_list_help') ?></small>
            </label>
<?php endif ?>
            <label class="choice"><input type="checkbox" name="verify_email" value="1"<?= !empty($input['verify_email']) ? ' checked' : '' ?>>
                <span><?= $h->t('share.verify_email') ?></span></label>
        </div>

        <div class="mode-section" data-mode-section="public">
            <label class="field">
                <span><?= $h->t('share.passphrase') ?></span>
                <input type="text" name="passphrase" value="" minlength="8" maxlength="200" autocomplete="off">
                <small class="muted"><?= $h->t('share.passphrase_help') ?></small>
            </label>
        </div>
<?php endif ?>
    </section>

    <section class="card">
        <h2><?= $h->t('share.details') ?></h2>
        <label class="field">
            <span><?= $h->t('share.link_title') ?></span>
            <input type="text" name="title" value="<?= $h->e($v('title')) ?>" maxlength="200" required>
        </label>
        <label class="field">
            <span><?= $h->t('share.message') ?></span>
            <textarea name="message" rows="3" maxlength="5000"><?= $h->e($v('message')) ?></textarea>
<?php if ($sensitive) : ?>
            <small class="muted"><?= $h->t('share.message_sensitive') ?></small>
<?php endif ?>
        </label>
        <div class="grid grid--tight">
            <label class="field">
                <span><?= $h->t('share.expires_days') ?></span>
                <input type="number" name="expires_days" min="1" max="<?= $h->e($rules['maxDays']) ?>" value="<?= $h->e($v('expires_days') === '' ? (string) $rules['defaultDays'] : $v('expires_days')) ?>">
                <small class="muted"><?= $h->t('share.max_days', ['max' => $rules['maxDays']]) ?></small>
            </label>
            <label class="field">
                <span><?= $h->t('share.max_per_recipient') ?></span>
                <input type="number" name="max_per_recipient" min="1" max="<?= $h->e($rules['perRecipient'] ?? 1000000) ?>"
                       value="<?= $h->e($v('max_per_recipient') === '' ? (string) ($rules['perRecipient'] ?? '') : $v('max_per_recipient')) ?>">
            </label>
            <label class="field">
                <span><?= $h->t('share.max_total') ?></span>
                <input type="number" name="max_total" min="1" value="<?= $h->e($v('max_total')) ?>">
            </label>
            <label class="field">
                <span><?= $h->t('share.max_per_window') ?></span>
                <span class="inline-fields">
                    <input type="number" name="max_per_window" min="1" value="<?= $h->e($v('max_per_window')) ?>" aria-label="<?= $h->t('share.max_per_window') ?>">
                    <?= $h->t('share.per') ?>
                    <input type="number" name="window_hours" min="1" value="<?= $h->e($v('window_hours')) ?>" aria-label="<?= $h->t('share.window_hours') ?>">
                    <?= $h->t('share.hours') ?>
                </span>
            </label>
        </div>
        <label class="choice"><input type="checkbox" name="notify" value="1"<?= !empty($input['notify']) ? ' checked' : '' ?>>
            <span><?= $h->t('share.notify') ?></span></label>
        <p class="muted small"><?= $h->t('share.limits_help') ?></p>
    </section>

    <button type="submit"><?= $h->t('share.create') ?></button>
</form>
<script src="<?= $h->asset('assets/js/suggest.js') ?>" defer></script>

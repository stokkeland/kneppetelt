<?php
/**
 * File browser: one folder of a space.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var callable(string, array<string, mixed>=): string $partial
 * @var \Kneppetelt\Files\Space $space
 * @var \Kneppetelt\Files\Item|null $folder
 * @var list<array{name: string, url: string}> $crumbs
 * @var list<array{item: \Kneppetelt\Files\Item, url: string, canModify: bool, canRaise: bool, canLower: bool, canShare: bool, canExpiry: bool}> $rows
 * @var bool $canUpload
 * @var bool $canPickUp
 * @var bool $canTrash
 * @var string $sort name, size, changed or expires
 * @var string $dir asc or desc
 * @var string $folderUrl
 * @var int $warnDays files expiring within this many days are flagged
 * @var array<string, mixed>|null $pickUp result of the last "Pick up new files"
 * @var bool $seesAll
 * @var list<string> $roles
 * @var int $used
 * @var list<array{value: string, label: string}> $targets
 * @var int $chunkBytes
 * @var int $maxBytes
 */
$spaceUrl = '/app/spaces/' . $space->slug;
// A column heading that sorts by it; selecting the current column again reverses the order.
$sortLink = static function (string $column, string $label, string $class = '') use ($h, $sort, $dir, $folderUrl): string {
    $next = $sort === $column && $dir === 'asc' ? 'desc' : 'asc';
    $mark = $sort === $column ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    $aria = $sort === $column ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '';

    return '<th' . ($class !== '' ? ' class="' . $class . '"' : '') . $aria . '><a class="sort-link" href="'
        . $h->url($folderUrl, ['sort' => $column, 'dir' => $next]) . '">' . $h->t($label) . $mark . '</a></th>';
};
$soon = time() + $warnDays * 86400;
?>
<div class="browse-head">
    <div>
        <nav class="crumbs" aria-label="<?= $h->t('files.location') ?>">
            <a href="<?= $h->url($spaceUrl) ?>"><?= $h->e($space->name) ?></a>
<?php foreach ($crumbs as $crumb) : ?>
            <span aria-hidden="true">/</span> <a href="<?= $h->url($crumb['url']) ?>"><?= $h->e($crumb['name']) ?></a>
<?php endforeach ?>
        </nav>
        <p class="muted small">
<?php if ($space->isSensitive()) : ?>
            <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
<?php if ($space->isInbox()) : ?>
            <span class="badge badge--info"><?= $h->t('space.kind.inbox') ?></span>
<?php endif ?>
            <?= $h->bytes($used) ?><?= $space->quotaBytes !== null ? ' / ' . $h->bytes($space->quotaBytes) : '' ?>
<?php if (!$seesAll) : ?>
            · <?= $h->t('files.own_only_note') ?>
<?php endif ?>
        </p>
    </div>
    <div class="button-row">
<?php if (array_filter($rows, static fn (array $r): bool => $r['canShare']) !== []) : ?>
        <form method="get" action="<?= $h->url('/app/share/new') ?>" id="share-form">
            <button type="submit"><?= $h->t('share.selected') ?></button>
        </form>
<?php endif ?>
<?php if ($canPickUp) : ?>
        <form method="post" action="<?= $h->url($spaceUrl . '/pick-up') ?>" data-confirm="<?= $h->t('files.pickup_confirm') ?>">
            <?= $h->csrf() ?>
            <button type="submit" class="button--secondary" title="<?= $h->t('files.pickup_help') ?>"><?= $h->t('files.pickup') ?></button>
        </form>
<?php endif ?>
<?php if ($canTrash) : ?>
        <a class="button button--secondary" href="<?= $h->url('/app/trash/' . $space->slug) ?>"><?= $h->t('files.trash') ?></a>
<?php endif ?>
    </div>
</div>
<?php if (is_array($pickUp)) : ?>
<?= $partial('partials/pickup_result', ['result' => $pickUp]) ?>
<?php endif ?>

<?php if ($canUpload) : ?>
<section class="card upload-panel" id="upload-panel"
         data-space="<?= $h->e($space->uuid) ?>"
         data-parent="<?= $h->e($folder?->uuid ?? '') ?>"
         data-api="<?= $h->url('/api/uploads') ?>"
         data-max="<?= $h->e($maxBytes) ?>"
         data-msg-too-large="<?= $h->t('upload.error.too_large', ['max' => \Kneppetelt\Files\UploadService::formatBytes($maxBytes)]) ?>"
         data-msg-failed="<?= $h->t('upload.failed') ?>"
         data-msg-done="<?= $h->t('upload.done') ?>">
    <div class="dropzone" id="dropzone">
        <p><?= $h->t('upload.drop_here') ?></p>
        <label class="button">
            <?= $h->t('upload.choose') ?>
            <input type="file" id="upload-input" multiple hidden>
        </label>
    </div>
    <ul class="upload-list" id="upload-list" aria-live="polite"></ul>
    <p class="compliance-note" role="note"><?= $h->t('compliance.staff') ?> <a href="<?= $h->url('/help/sensitive-files') ?>"><?= $h->t('compliance.more') ?></a></p>
    <form method="post" action="<?= $h->url($spaceUrl . '/folders') ?>" class="inline-fields">
        <?= $h->csrf() ?>
        <input type="hidden" name="parent" value="<?= $h->e($folder?->uuid ?? '') ?>">
        <input type="text" name="name" maxlength="255" required placeholder="<?= $h->t('files.new_folder_name') ?>" aria-label="<?= $h->t('files.new_folder_name') ?>">
        <button type="submit" class="button--secondary"><?= $h->t('files.new_folder') ?></button>
    </form>
</section>
<?php endif ?>

<?php if ($rows === []) : ?>
<p class="muted"><?= $h->t('files.empty') ?></p>
<?php else : ?>
<table class="table files">
    <thead>
        <tr><th class="check"><span class="visually-hidden"><?= $h->t('share.pick') ?></span></th><?= $sortLink('name', 'files.name') ?><?= $sortLink('size', 'files.size', 'num') ?><?= $sortLink('changed', 'files.modified') ?><?= $sortLink('expires', 'files.expires') ?><th><span class="visually-hidden"><?= $h->t('files.actions') ?></span></th></tr>
    </thead>
    <tbody>
<?php foreach ($rows as $row) :
    $item = $row['item']; ?>
        <tr>
            <td class="check">
<?php if ($row['canShare']) : ?>
                <input type="checkbox" form="share-form" name="items[]" value="<?= $h->e($item->uuid) ?>" aria-label="<?= $h->t('share.pick_file', ['name' => $item->name]) ?>">
<?php endif ?>
            </td>
            <td>
                <span class="file-icon" aria-hidden="true"><?= $item->isFolder ? '📁' : '📄' ?></span>
<?php if ($item->isFolder || $item->isReleased()) : ?>
                <a href="<?= $h->url($row['url']) ?>"><?= $h->e($item->name) ?></a>
<?php else : ?>
                <span><?= $h->e($item->name) ?></span>
<?php endif ?>
<?php if ($item->classification === 'sensitive' && !$space->isSensitive()) : ?>
                <span class="badge badge--sensitive"><?= $h->t('files.sensitive') ?></span>
<?php endif ?>
<?php if ($item->scanStatus === 'pending') : ?>
                <span class="badge badge--info" title="<?= $h->t('files.scan_pending_help') ?>"><?= $h->t('files.scan_pending') ?></span>
<?php elseif ($item->scanStatus === 'skipped') : ?>
                <span class="badge badge--warning" title="<?= $h->e($item->scanDetail ?? '') ?>"><?= $h->t('files.scan_skipped') ?></span>
<?php endif ?>
            </td>
            <td class="num nowrap"><?= $item->isFolder ? '' : $h->bytes($item->size) ?></td>
            <td class="nowrap small"><?= $h->datetime($item->updatedAt) ?></td>
            <td class="nowrap small">
<?php if ($item->isFolder) : ?>
<?php elseif ($item->expiresAt === null) : ?>
                <span class="muted"><?= $h->t('files.expires_never') ?></span>
<?php else : ?>
                <?= $h->datetime($item->expiresAt) ?>
<?php if (strtotime($item->expiresAt . ' UTC') <= $soon) : ?>
                <span class="badge badge--warning"><?= $h->t('files.expires_soon') ?></span>
<?php endif ?>
<?php endif ?>
            </td>
            <td class="row-actions">
<?php if ($row['canModify'] || $row['canRaise'] || $row['canLower'] || $row['canShare'] || $row['canExpiry'] || $targets !== []) : ?>
                <details class="menu">
                    <summary><?= $h->t('files.actions') ?></summary>
                    <div class="menu__body">
<?php if ($row['canShare']) : ?>
                        <a class="button" href="<?= $h->url('/app/share/new', ['items[]' => $item->uuid]) ?>"><?= $h->t('share.share') ?></a>
<?php endif ?>
<?php if ($row['canModify']) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/rename') ?>" class="inline-fields">
                            <?= $h->csrf() ?>
                            <input type="text" name="name" value="<?= $h->e($item->name) ?>" maxlength="255" required aria-label="<?= $h->t('files.new_name') ?>">
                            <button type="submit" class="button--secondary"><?= $h->t('files.rename') ?></button>
                        </form>
<?php endif ?>
<?php if ($targets !== []) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/copy') ?>" class="inline-fields">
                            <?= $h->csrf() ?>
                            <select name="target" aria-label="<?= $h->t('files.destination') ?>">
<?php foreach ($targets as $target) : ?>
                                <option value="<?= $h->e($target['value']) ?>"><?= $h->e($target['label']) ?></option>
<?php endforeach ?>
                            </select>
<?php if ($row['canModify']) : ?>
                            <button type="submit" class="button--secondary" formaction="<?= $h->url('/app/items/' . $item->uuid . '/move') ?>"><?= $h->t('files.move') ?></button>
<?php endif ?>
<?php if ($item->isReleased()) : ?>
                            <button type="submit" class="button--secondary"><?= $h->t('files.copy') ?></button>
<?php endif ?>
                        </form>
<?php endif ?>
<?php if ($row['canExpiry']) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/expiry') ?>" class="inline-fields">
                            <?= $h->csrf() ?>
                            <input type="date" name="date" value="<?= $h->e($item->expiresAt === null ? '' : substr($item->expiresAt, 0, 10)) ?>" min="<?= $h->e(gmdate('Y-m-d', time() + 86400)) ?>" aria-label="<?= $h->t('files.expires') ?>">
                            <button type="submit" class="button--secondary"><?= $h->t('files.expiry_set') ?></button>
<?php if ($item->expiresAt !== null) : ?>
                            <button type="submit" name="never" value="1" class="button--secondary"><?= $h->t('files.expiry_never') ?></button>
<?php endif ?>
                        </form>
<?php endif ?>
<?php if ($row['canRaise']) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/sensitive') ?>">
                            <?= $h->csrf() ?>
                            <button type="submit" class="button--secondary"><?= $h->t('files.mark_sensitive') ?></button>
                        </form>
<?php endif ?>
<?php if ($row['canLower']) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/standard') ?>" class="inline-fields">
                            <?= $h->csrf() ?>
                            <input type="text" name="reason" required minlength="5" maxlength="500" placeholder="<?= $h->t('files.reason') ?>" aria-label="<?= $h->t('files.reason') ?>">
                            <button type="submit" class="button--secondary"><?= $h->t('files.mark_standard') ?></button>
                        </form>
<?php endif ?>
<?php if ($row['canModify']) : ?>
                        <form method="post" action="<?= $h->url('/app/items/' . $item->uuid . '/delete') ?>"
                              data-confirm="<?= $h->t($item->isFolder ? 'files.delete_folder_confirm' : 'files.delete_confirm', ['name' => $item->name]) ?>">
                            <?= $h->csrf() ?>
                            <button type="submit" class="button--danger"><?= $h->t('files.delete') ?></button>
                        </form>
<?php endif ?>
                    </div>
                </details>
<?php endif ?>
            </td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>
<script src="<?= $h->asset('assets/js/upload.js') ?>" defer></script>

<?php
/**
 * Result of "Re-read files from storage" / "Pick up new files".
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var array<string, mixed> $result added, removed, changed, skipped, waiting, skipped_names, waiting_names
 */
$count = static fn (string $key): int => (int) ($result[$key] ?? 0);
$names = static fn (string $key): array => array_values(array_filter((array) ($result[$key] ?? []), 'is_string'));
?>
<div class="alert alert--info" role="status">
    <p><?= $h->t('files.pickup_result', [
        'added' => $count('added'), 'changed' => $count('changed'), 'removed' => $count('removed'),
    ]) ?></p>
<?php if ($count('added') + $count('changed') > 0) : ?>
    <p class="small"><?= $h->t('files.pickup_scanning') ?></p>
<?php endif ?>
<?php if ($count('waiting') > 0) : ?>
    <details>
        <summary><?= $h->t('files.pickup_waiting', ['count' => $count('waiting')]) ?></summary>
        <ul class="small"><?php foreach ($names('waiting_names') as $name) : ?><li><?= $h->e($name) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>
<?php if ($count('skipped') > 0) : ?>
    <details>
        <summary><?= $h->t('files.pickup_skipped', ['count' => $count('skipped')]) ?></summary>
        <ul class="small"><?php foreach ($names('skipped_names') as $name) : ?><li><?= $h->e($name) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>
</div>

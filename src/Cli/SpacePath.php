<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceRepository;

/** Resolves "SLUG" or "SLUG/folder/file.pdf" from the command line. */
final class SpacePath
{
    /** @return array{0: Space, 1: ?Item} the space and the item (null for the space root) */
    public static function resolve(App $app, string $ref): array
    {
        $parts = array_values(array_filter(explode('/', trim($ref, '/')), static fn (string $p): bool => $p !== ''));
        $space = $parts === [] ? null : $app->services->get(SpaceRepository::class)->findBySlug(array_shift($parts));
        if ($space === null) {
            throw new UserError('files.error.not_found');
        }
        try {
            $item = $app->services->get(ItemRepository::class)->byPath($space->id, $parts);
        } catch (\OutOfBoundsException) {
            throw new UserError('files.error.not_found');
        }

        return [$space, $item];
    }
}

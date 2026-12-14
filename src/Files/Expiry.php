<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Core\Settings;

/** When a new file expires: the space's own default, else the site setting. */
final class Expiry
{
    /** Days for new files in $space; 0 means never. */
    public static function daysFor(Space $space, Settings $settings): int
    {
        $days = $space->defaultExpiryDays ?? (int) $settings->get('items.default_expiry_days', 60);

        return max(0, min(3650, $days));
    }

    /** The expiry time (UTC) for a file created now in $space, or null for never. */
    public static function forNewFile(Space $space, Settings $settings): ?string
    {
        $days = self::daysFor($space, $settings);

        return $days === 0 ? null : gmdate('Y-m-d H:i:s', time() + $days * 86400);
    }
}

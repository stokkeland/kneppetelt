<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * The version of this code: the latest release in CHANGELOG.md (a unit test checks that
 * they match). Between releases it stays at the last one.
 *
 * Shown to administrators and on the command line only. Visitors never see it, as it would
 * tell an attacker which fixes are missing.
 */
final class Version
{
    public const NUMBER = '1.0.0';
}

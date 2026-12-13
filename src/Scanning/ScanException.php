<?php

declare(strict_types=1);

namespace Kneppetelt\Scanning;

/** clamd could not be reached or could not scan. The file stays "pending". */
final class ScanException extends \RuntimeException
{
}

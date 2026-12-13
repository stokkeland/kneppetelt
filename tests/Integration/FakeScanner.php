<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Scanning\ClamavScanner;
use Kneppetelt\Scanning\ScanException;

/** clamd stand-in: "infected" when the file contains VIRUS-MARKER; can pretend to be down. */
final class FakeScanner extends ClamavScanner
{
    public bool $down = false;

    public function __construct()
    {
        parent::__construct('tcp://127.0.0.1:1');
    }

    public function ping(): bool
    {
        return !$this->down;
    }

    public function scanStream($in): array
    {
        if ($this->down) {
            throw new ScanException('clamd down (test)');
        }
        $data = (string) stream_get_contents($in);

        return str_contains($data, 'VIRUS-MARKER') ? ['infected' => true, 'detail' => 'Test.Marker'] : ['infected' => false, 'detail' => 'OK'];
    }
}

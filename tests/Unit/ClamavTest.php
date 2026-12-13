<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Scanning\ClamavScanner;
use Kneppetelt\Scanning\ScanException;
use Kneppetelt\Web\Controllers\FilesController;
use PHPUnit\Framework\TestCase;

final class ClamavTest extends TestCase
{
    public function testRepliesAreParsed(): void
    {
        $this->assertSame(['infected' => false, 'detail' => 'OK'], ClamavScanner::parseResult("stream: OK\0"));
        $this->assertSame(
            ['infected' => true, 'detail' => 'Win.Test.EICAR_HDB-1'],
            ClamavScanner::parseResult("stream: Win.Test.EICAR_HDB-1 FOUND\0"),
        );
    }

    public function testErrorsAreNotTreatedAsClean(): void
    {
        foreach (["INSTREAM size limit exceeded. ERROR\0", '', "stream: Can't allocate memory ERROR\0"] as $reply) {
            try {
                ClamavScanner::parseResult($reply);
                $this->fail('Accepted an error reply: ' . $reply);
            } catch (ScanException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnreachableDaemonFailsClosed(): void
    {
        $scanner = new ClamavScanner('tcp://127.0.0.1:1', 2);
        $this->assertFalse($scanner->ping());
        $this->expectException(ScanException::class);
        $scanner->scanStream(STDIN);
    }

    public function testDownloadFilenameHeader(): void
    {
        $this->assertSame(
            'attachment; filename="r_sum_ _1_.pdf"; filename*=UTF-8\'\'r%C3%A9sum%C3%A9%20%221%22.pdf',
            FilesController::disposition('résumé "1".pdf'),
        );
    }
}

<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Storage\Drivers\AzureBlobStorage;
use PHPUnit\Framework\TestCase;

/**
 * Azure Blob driver: request shape and Shared Key signing. (Not tested
 * against a live account here; see docs/plan/08-roadmap.md.)
 */
final class AzureBlobTest extends TestCase
{
    private const KEY = 'Eby8vdM02xNOcqFlqUwJPLlmEtlCDXJ1OUzFT50uSRZ6IFsuFq2UVErCz4I6tq/K1SZFPTOtr/KBHBeksoGMGw==';

    public function testStringToSignFollowsTheSpecification(): void
    {
        $azure = new AzureBlobStorage(new FakeHttpClient(200, ''), 'myaccount', self::KEY, 'files');
        $string = $azure->stringToSign('PUT', '/files/a%20b.txt', ['comp' => 'block', 'BlockId' => 'YQ=='], [
            'content-length' => '0',
            'content-type' => 'application/octet-stream',
            'x-ms-version' => '2023-11-03',
            'x-ms-date' => 'Fri, 11 Dec 2026 10:00:00 GMT',
        ]);

        $expected = implode("\n", [
            'PUT', '', '', '', '', 'application/octet-stream', '', '', '', '', '', '',
            'x-ms-date:Fri, 11 Dec 2026 10:00:00 GMT',
            'x-ms-version:2023-11-03',
            "/myaccount/files/a%20b.txt\nblockid:YQ==\ncomp:block",
        ]);
        $this->assertSame($expected, $string, 'zero length signs as empty; x-ms headers and query sorted; query names lower-cased');
    }

    public function testUploadSendsSignedPutFromFile(): void
    {
        $http = new FakeHttpClient(201, '');
        $azure = new AzureBlobStorage($http, 'myaccount', self::KEY, 'files');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'az');
        file_put_contents($tmp, 'data!');

        $azure->putFile('space/dir/report 1.pdf', $tmp);

        $this->assertSame('PUT', $http->last['method']);
        $this->assertSame('https://myaccount.blob.core.windows.net/files/space/dir/report%201.pdf', $http->last['url']);
        $this->assertSame('BlockBlob', $http->last['headers']['x-ms-blob-type'] ?? null);
        $this->assertSame('5', $http->last['headers']['content-length'] ?? null);
        $this->assertMatchesRegularExpression('#^SharedKey myaccount:[A-Za-z0-9+/]+=*$#', $http->last['headers']['authorization'] ?? '');
        $this->assertSame(['path' => $tmp, 'offset' => 0, 'length' => 5], $http->last['fileBody']);
        unlink($tmp);
    }

    public function testListingIsParsedIntoFilesAndVirtualFolders(): void
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><EnumerationResults><Blobs>'
            . '<Blob><Name>space/a.txt</Name><Properties><Content-Length>3</Content-Length></Properties></Blob>'
            . '<Blob><Name>space/sub/deep/b.txt</Name><Properties><Content-Length>7</Content-Length></Properties></Blob>'
            . '</Blobs><NextMarker/></EnumerationResults>';
        $azure = new AzureBlobStorage(new FakeHttpClient(200, $xml), 'myaccount', self::KEY, 'files');

        $entries = iterator_to_array($azure->listTree('space'), false);

        $this->assertSame([
            ['key' => 'space/a.txt', 'size' => 3, 'isFolder' => false],
            ['key' => 'space/sub', 'size' => 0, 'isFolder' => true],
            ['key' => 'space/sub/deep', 'size' => 0, 'isFolder' => true],
            ['key' => 'space/sub/deep/b.txt', 'size' => 7, 'isFolder' => false],
        ], $entries);
    }

    public function testInvalidNamesAreRefused(): void
    {
        $this->expectException(\Kneppetelt\Storage\StorageException::class);
        new AzureBlobStorage(new FakeHttpClient(200, ''), 'My_Account', self::KEY, 'files');
    }
}

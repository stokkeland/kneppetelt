<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Storage\Drivers\LocalStorage;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageKey;
use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/knp-storage-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        (new LocalStorage(dirname($this->root)))->deleteFolder(basename($this->root));
    }

    public function testKeysCannotEscapeTheRoot(): void
    {
        foreach (['../etc/passwd', 'a/../../b', '/abs', 'a//b', 'a\\b', "a\0b", 'a/./b', 'a/', ''] as $key) {
            try {
                StorageKey::assertSafe($key);
                $this->fail("Accepted unsafe key: {$key}");
            } catch (StorageException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('space/a b/c.pdf', StorageKey::assertSafe('space/a b/c.pdf'));
        $this->assertSame('space/.kneppetelt-trash/x', StorageKey::join('space', '.kneppetelt-trash', 'x'));
    }

    public function testNamesAreCleaned(): void
    {
        $this->assertSame('report_ final_.pdf', StorageKey::cleanName('report: final?.pdf'));
        $this->assertSame('Å.txt', StorageKey::cleanName("A\u{030A}.txt"), 'decomposed Unicode becomes NFC');
        $this->assertSame('_CON.txt', StorageKey::cleanName('CON.txt'));
        $this->assertSame('a', StorageKey::cleanName('  a. '));
        $this->assertNull(StorageKey::cleanName('..'));
        $this->assertNull(StorageKey::cleanName(" \t"));
        $long = StorageKey::cleanName(str_repeat('é', 300) . '.docx');
        $this->assertNotNull($long);
        $this->assertLessThanOrEqual(255, strlen($long));
        $this->assertStringEndsWith('.docx', $long);
        $this->assertTrue(mb_check_encoding($long, 'UTF-8'));
    }

    public function testSpaceRootsAndOverlap(): void
    {
        $this->assertSame('accounting/2026', StorageKey::cleanRoot(' /Accounting/2026/ '));
        $this->assertNull(StorageKey::cleanRoot('../x'));
        $this->assertNull(StorageKey::cleanRoot('.hidden'));
        $this->assertTrue(StorageKey::overlaps('a', 'a'));
        $this->assertTrue(StorageKey::overlaps('a', 'a/b'));
        $this->assertTrue(StorageKey::overlaps('a/b', 'a'));
        $this->assertFalse(StorageKey::overlaps('a', 'ab'));
        $this->assertFalse(StorageKey::overlaps('a/b', 'a/c'));
    }

    public function testLocalDriverRoundTrip(): void
    {
        $storage = new LocalStorage($this->root);
        $storage->check();

        $tmp = (string) tempnam(sys_get_temp_dir(), 'knp');
        file_put_contents($tmp, 'hello world');
        $storage->putFile('space/docs/a.txt', $tmp);
        $this->assertSame(['size' => 11, 'isFolder' => false], $storage->stat('space/docs/a.txt'));
        $this->assertSame(['size' => 0, 'isFolder' => true], $storage->stat('space/docs'));

        $out = fopen('php://memory', 'w+b');
        $this->assertIsResource($out);
        $storage->readTo('space/docs/a.txt', $out, 6, 5);
        rewind($out);
        $this->assertSame('world', stream_get_contents($out));

        $storage->copy('space/docs/a.txt', 'space/docs/b.txt');
        $storage->move('space/docs', 'space/moved');
        $keys = array_map(static fn (array $e): string => $e['key'], iterator_to_array($storage->listTree('space'), false));
        sort($keys);
        $this->assertSame(['space/moved', 'space/moved/a.txt', 'space/moved/b.txt'], $keys);

        $storage->deleteFolder('space/moved');
        $this->assertNull($storage->stat('space/moved'));
    }

    public function testMoveRefusesToOverwrite(): void
    {
        $storage = new LocalStorage($this->root);
        $storage->createFolder('s/a');
        $storage->createFolder('s/b');
        $this->expectException(StorageException::class);
        $storage->move('s/a', 's/b');
    }
}

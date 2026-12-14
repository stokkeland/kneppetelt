<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Scanning\ScanService;

final class FileOperationsTest extends FilesTestCase
{
    private function expectUserError(string $key, callable $work): void
    {
        try {
            $work();
            $this->fail("Expected {$key}");
        } catch (UserError $e) {
            $this->assertSame($key, $e->key);
        }
    }

    public function testUploadStoresReadableFileWithHashAndScan(): void
    {
        $item = $this->upload('contributor', $this->standard, 'report: Q1?.txt', str_repeat('abc', 1000));

        $this->assertSame('report_ Q1_.txt', $item->name);
        $this->assertSame('clean', $item->scanStatus);
        $this->assertSame(hash('sha256', str_repeat('abc', 1000)), $item->sha256);
        $this->assertFileExists($this->storageRoot . '/std/report_ Q1_.txt');
        $this->assertSame(str_repeat('abc', 1000), $this->read($item));

        $again = $this->upload('contributor', $this->standard, 'report: Q1?.txt', 'x');
        $this->assertSame('report_ Q1_ (2).txt', $again->name);
    }

    public function testInfectedUploadsNeverReachTheStorage(): void
    {
        $this->expectUserError('upload.error.infected', fn () => $this->upload('contributor', $this->standard, 'bad.exe', 'xx VIRUS-MARKER xx'));
        $this->assertFileDoesNotExist($this->storageRoot . '/std/bad.exe');
    }

    public function testPendingScanBlocksDownloadUntilCronScans(): void
    {
        $this->scanner->down = true;
        $item = $this->upload('contributor', $this->standard, 'later.txt', 'VIRUS-MARKER');
        $this->assertSame('pending', $item->scanStatus);
        $this->assertFalse($item->isReleased());

        $this->scanner->down = false;
        $stats = $this->app->services->get(ScanService::class)->scanPending();
        $this->assertSame(1, $stats['infected']);

        $after = $this->app->services->get(ItemRepository::class)->find($item->id);
        $this->assertNotNull($after);
        $this->assertSame('infected', $after->scanStatus);
        $this->assertTrue($after->isDeleted());
        $this->assertFileDoesNotExist($this->storageRoot . '/std/later.txt');
        $this->assertFileExists($this->storageRoot . '/' . ScanService::QUARANTINE . '/' . $item->uuid . '-later.txt');
    }

    public function testChunkOffsetsAndSizesAreEnforced(): void
    {
        $uploads = $this->app->services->get(UploadService::class);
        $user = $this->users['contributor'];
        $start = $uploads->start($user, $this->standard, null, 'a.bin', 10);
        $this->expectUserError('upload.error.offset', fn () => $uploads->append($user, $start['upload'], 3, $this->stream('12345')));
        $this->assertSame(5, $uploads->append($user, $start['upload'], 0, $this->stream('12345')));
        $this->expectUserError('upload.error.incomplete', fn () => $uploads->complete($user, $start['upload'], Actor::user($user)));

        $this->expectUserError('upload.error.chunk_size', fn () => $uploads->append($user, $start['upload'], 5, $this->stream('1234567')));
        $this->assertSame(['received' => 5, 'total' => 10], $uploads->status($user, $start['upload']));
        $this->expectUserError('upload.error.expired', fn () => $uploads->status($this->users['manager'], $start['upload']));
    }

    public function testQuotaIsEnforced(): void
    {
        $this->app->services->get(SpaceService::class)->update($this->standard, [
            'name' => 'Standard', 'description' => '', 'classification' => 'standard', 'quota_gb' => '0.000001', 'reason' => '',
        ], Actor::cli());
        $space = $this->app->services->get(\Kneppetelt\Files\SpaceRepository::class)->find($this->standard->id);
        $this->assertNotNull($space);

        $this->upload('contributor', $space, 'small.txt', str_repeat('a', 500));
        $this->expectUserError('files.error.quota', fn () => $this->upload('contributor', $space, 'big.txt', str_repeat('a', 1000)));
    }

    public function testSensitiveContentNeverMovesToStandard(): void
    {
        $contributor = $this->users['contributor'];
        $actor = Actor::user($contributor);
        $secret = $this->upload('contributor', $this->sensitive, 'secret.txt', 's');
        $plain = $this->upload('contributor', $this->standard, 'plain.txt', 'p');

        $files = $this->files();
        $this->expectUserError('files.error.sensitive_to_standard', fn () => $files->move($contributor, $secret, $this->standard, null, $actor));
        $this->expectUserError('files.error.sensitive_to_standard', fn () => $files->copy($contributor, $secret, $this->standard, null, $actor));

        // Standard to sensitive is allowed (decision 23).
        $copy = $this->files()->copy($contributor, $plain, $this->sensitive, null, $actor);
        $this->assertTrue($this->files()->isSensitive($copy));

        // An item marked sensitive, or inside a sensitive folder, counts as sensitive too.
        $folder = $this->folder('contributor', $this->standard, 'Private');
        $this->files()->setClassification($contributor, $folder, true, '', $actor);
        $inside = $this->upload('contributor', $this->standard, 'inside.txt', 'i', $folder);
        $this->assertTrue($this->files()->isSensitive($inside));
        $this->expectUserError('files.error.sensitive_to_standard', fn () => $files->move($contributor, $inside, $this->standard, null, $actor));

        // Only managers may remove a marking, and only with a reason.
        $folder = $this->app->services->get(ItemRepository::class)->find($folder->id) ?? $folder;
        $this->expectUserError('files.error.forbidden', fn () => $files->setClassification($contributor, $folder, false, 'because', $actor));
        $manager = $this->users['manager'];
        $managerActor = Actor::user($manager);
        $this->expectUserError('files.error.reason_required', fn () => $files->setClassification($manager, $folder, false, '', $managerActor));
        $this->files()->setClassification($manager, $folder, false, 'Approved for release', Actor::user($manager));
        $this->assertFalse($this->files()->isSensitive($inside));
    }

    public function testMoveRenameDeleteRestoreKeepStorageInStep(): void
    {
        $user = $this->users['contributor'];
        $actor = Actor::user($user);
        $files = $this->files();
        $a = $this->folder('contributor', $this->standard, 'A');
        $b = $this->folder('contributor', $this->standard, 'B');
        $file = $this->upload('contributor', $this->standard, 'f.txt', 'content', $a);

        $this->expectUserError('files.error.into_itself', fn () => $files->move($user, $a, $this->standard, $a, $actor));

        $files->move($user, $a, $this->standard, $b, $actor);
        $files->rename($user, $b, 'Bee', $actor);
        $this->assertFileExists($this->storageRoot . '/std/Bee/A/f.txt');
        $moved = $this->app->services->get(ItemRepository::class)->find($file->id);
        $this->assertNotNull($moved);
        $this->assertSame('std/Bee/A/f.txt', $moved->storageKey);
        $this->assertSame('content', $this->read($moved));

        $bee = $this->app->services->get(ItemRepository::class)->find($b->id);
        $this->assertNotNull($bee);
        $files->delete($user, $bee, $actor);
        $this->assertDirectoryDoesNotExist($this->storageRoot . '/std/Bee');
        $this->assertCount(1, $files->trash($user, $this->standard));

        // A new folder may take the deleted one's name; restoring then conflicts.
        $this->folder('contributor', $this->standard, 'Bee');
        $trashed = $this->app->services->get(ItemRepository::class)->find($b->id);
        $this->assertNotNull($trashed);
        $this->expectUserError('files.error.name_taken', fn () => $files->restore($user, $trashed, $actor));
    }

    public function testRestoreAndPurge(): void
    {
        $user = $this->users['contributor'];
        $actor = Actor::user($user);
        $folder = $this->folder('contributor', $this->standard, 'Docs');
        $this->upload('contributor', $this->standard, 'x.txt', 'x', $folder);

        $this->files()->delete($user, $folder, $actor);
        $restored = $this->files()->restore($user, $this->app->services->get(ItemRepository::class)->find($folder->id) ?? $folder, $actor);
        $this->assertFalse($restored->isDeleted());
        $this->assertFileExists($this->storageRoot . '/std/Docs/x.txt');

        $this->files()->delete($user, $restored, $actor);
        $this->app->db?->execute('UPDATE items SET deleted_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE deleted_at IS NOT NULL');
        $this->assertSame(2, $this->files()->purgeTrash());
        $this->assertNull($this->app->services->get(ItemRepository::class)->find($folder->id));
        $this->assertDirectoryDoesNotExist($this->storageRoot . '/std/' . \Kneppetelt\Files\FileService::TRASH . '/' . $folder->uuid);
    }

    public function testOwnedOnlyUsersSeeOnlyTheirOwnFiles(): void
    {
        $this->upload('contributor', $this->standard, 'team.txt', 't');
        $mine = $this->upload('owned_only', $this->standard, 'mine.txt', 'm');
        $this->upload('owned_only2', $this->standard, 'theirs.txt', 'o');

        $names = array_map(static fn ($i) => $i->name, $this->files()->listFolder($this->users['owned_only'], $this->standard, null));
        $this->assertSame(['mine.txt'], $names);
        $this->expectUserError('files.error.not_found', fn () => $this->files()->resolve($this->users['owned_only'], $this->standard, 'team.txt'));
        $this->assertSame($mine->id, $this->files()->resolve($this->users['owned_only'], $this->standard, 'mine.txt')?->id);
        $this->assertCount(3, $this->files()->listFolder($this->users['viewer'], $this->standard, null));
    }

    public function testReindexPicksUpOutsideChanges(): void
    {
        $kept = $this->upload('contributor', $this->standard, 'kept.txt', 'k');
        $gone = $this->upload('contributor', $this->standard, 'gone.txt', 'g');
        mkdir($this->storageRoot . '/std/Dropped');
        file_put_contents($this->storageRoot . '/std/Dropped/new.txt', 'new');
        file_put_contents($this->storageRoot . '/std/kept.txt', 'changed size');
        unlink($this->storageRoot . '/std/gone.txt');
        // Decomposed Unicode (NFD): the app only accepts names it would have produced itself (NFC).
        file_put_contents($this->storageRoot . "/std/A\u{030A}.txt", 'x');
        // Settled: written more than spaces.pickup_settle_seconds ago.
        foreach (['Dropped/new.txt', 'kept.txt', "A\u{030A}.txt"] as $file) {
            touch($this->storageRoot . '/std/' . $file, time() - 600);
        }

        $stats = $this->app->services->get(SpaceService::class)->reindex($this->standard, Actor::cli());

        $this->assertSame(['added' => 2, 'removed' => 1, 'changed' => 1, 'skipped' => 1, 'waiting' => 0], array_intersect_key($stats, array_flip([
            'added', 'removed', 'changed', 'skipped', 'waiting',
        ])));
        $this->assertSame(["A\u{030A}.txt"], $stats['skipped_names']);
        $items = $this->app->services->get(ItemRepository::class);
        $this->assertSame('pending', $items->find($kept->id)?->scanStatus);
        $this->assertTrue($items->find($gone->id)?->isDeleted());
    }

    public function testSpacesNeverOverlap(): void
    {
        $storage = $this->app->services->get(\Kneppetelt\Storage\StorageService::class)->all()[0];
        $this->expectUserError('space.error.overlap', fn () => $this->app->services->get(SpaceService::class)->create([
            'name' => 'Inner', 'slug' => 'inner', 'description' => '', 'storage_id' => $storage['id'],
            'root_path' => 'std/inner', 'kind' => 'share', 'classification' => 'standard', 'quota_gb' => '',
        ], Actor::cli()));
    }

    public function testFilesStillArrivingAreLeftForLater(): void
    {
        $root = $this->storageRoot . '/std/';
        file_put_contents($root . 'big.iso', 'still being written');
        file_put_contents($root . 'video.mp4.filepart', 'partial');
        file_put_contents($root . '.hidden-upload', 'partial');
        file_put_contents($root . 'done.pdf', 'finished');
        touch($root . 'video.mp4.filepart', time() - 600);
        touch($root . 'done.pdf', time() - 600);
        $spaces = $this->app->services->get(SpaceService::class);

        $stats = $spaces->reindex($this->standard, Actor::cli());
        $this->assertSame(1, $stats['added']);
        $this->assertSame(3, $stats['waiting']);
        $this->assertContains('big.iso', $stats['waiting_names']);
        $items = $this->app->services->get(ItemRepository::class);
        $this->assertNull($items->childByName($this->standard->id, null, 'big.iso'));

        // Once the transfer has finished (no change for a while), it is picked up.
        touch($root . 'big.iso', time() - 600);
        $this->assertSame(1, $spaces->reindex($this->standard, Actor::cli())['added']);
        $this->assertSame('pending', $items->childByName($this->standard->id, null, 'big.iso')?->scanStatus);
    }

    public function testOnlyManagersPickUpAndOnlyInMarkedSpaces(): void
    {
        $spaces = $this->app->services->get(SpaceService::class);
        file_put_contents($this->storageRoot . '/std/sftp.txt', 'x');
        touch($this->storageRoot . '/std/sftp.txt', time() - 600);

        $this->expectUserError('files.error.forbidden', fn () => $spaces->pickUp($this->users['manager'], $this->standard, Actor::cli()));
        $spaces->setExternalUploads($this->standard, true, Actor::cli());
        $space = $this->app->services->get(\Kneppetelt\Files\SpaceRepository::class)->find($this->standard->id);
        $this->assertNotNull($space);
        $this->assertTrue($space->externalUploads);

        $this->expectUserError('files.error.forbidden', fn () => $spaces->pickUp($this->users['contributor'], $space, Actor::cli()));
        $this->assertSame(1, $spaces->pickUp($this->users['manager'], $space, Actor::user($this->users['manager']))['added']);
    }
}

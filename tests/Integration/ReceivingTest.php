<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\InboxCleanup;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\Space;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadOwner;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Receiving\ReceivingService;
use Kneppetelt\Receiving\UploadRequest;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Storage\StorageService;

final class ReceivingTest extends FilesTestCase
{
    private Space $inbox;
    private Space $sensitiveInbox;

    protected function setUp(): void
    {
        parent::setUp();
        $cli = Actor::cli();
        // Most tests use the simplest mode, one link for anyone, which is off by default.
        $this->app->settings->set('uploads.identified_only', false);
        $storage = $this->app->services->get(StorageService::class)->all()[0];
        $spaces = $this->app->services->get(SpaceService::class);
        $this->inbox = $spaces->create(['name' => 'Inbox', 'slug' => 'inbox', 'description' => '', 'storage_id' => $storage['id'],
            'root_path' => 'inbox', 'kind' => 'inbox', 'classification' => 'standard', 'quota_gb' => ''], $cli);
        $this->sensitiveInbox = $spaces->create(['name' => 'Secure inbox', 'slug' => 'secure-inbox', 'description' => '',
            'storage_id' => $storage['id'], 'root_path' => 'secure', 'kind' => 'inbox', 'classification' => 'sensitive', 'quota_gb' => ''], $cli);
        foreach ($this->roleGroups as $role => $group) {
            $spaces->grant($this->inbox, $group, $role, $cli);
            $spaces->grant($this->sensitiveInbox, $group, $role, $cli);
        }
    }

    /**
     * @param array<string, string> $o
     * @return array{space: string, mode: string, title: string, message: string, expires_days: string, max_files: string,
     *     max_total_mb: string, max_file_mb: string, extensions: string, emails: string, users: string, verify_email: bool}
     */
    private function input(array $o): array
    {
        $s = static fn (string $k, string $d = ''): string => $o[$k] ?? $d;

        return [
            'space' => $s('space', $this->inbox->uuid), 'mode' => $s('mode', 'public'), 'title' => $s('title', 'Tax documents'),
            'message' => $s('message'), 'expires_days' => $s('expires_days'), 'max_files' => $s('max_files'),
            'max_total_mb' => $s('max_total_mb'), 'max_file_mb' => $s('max_file_mb'), 'extensions' => $s('extensions'),
            'emails' => $s('emails'), 'users' => $s('users'), 'verify_email' => $s('verify_email') === '1',
        ];
    }

    private function receiving(): ReceivingService
    {
        return $this->app->services->get(ReceivingService::class);
    }

    private function expectUserError(string $key, callable $work): void
    {
        try {
            $work();
            $this->fail("Expected {$key}");
        } catch (UserError $e) {
            $this->assertSame($key, $e->key);
        }
    }

    private function token(string $url): string
    {
        return substr($url, strrpos($url, '/') + 1);
    }

    /**
     * Sends $content through a request the way the /r/ page does.
     *
     * @param array<string, mixed>|null $recipient
     */
    private function send(UploadRequest $request, ?array $recipient, UploadOwner $owner, string $name, string $content): Item
    {
        $uploads = $this->app->services->get(UploadService::class);
        $start = $this->receiving()->startUpload($request, $recipient, $owner, $name, strlen($content));
        $uploads->append($owner, $start['upload'], 0, $this->stream($content));

        return $this->receiving()->completeUpload($request, $recipient, null, $owner, $start['upload'], Actor::cli());
    }

    private function item(?int $id): ?Item
    {
        return $id === null ? null : $this->app->services->get(ItemRepository::class)->find($id);
    }

    private function sql(string $sql): void
    {
        $this->app->db?->execute($sql);
    }

    public function testARequestFolderCanLeaveTheTrash(): void
    {
        $manager = $this->users['manager'];
        $request = $this->receiving()->create($manager, $this->input([]), Actor::user($manager))['request'];
        $file = $this->send($request, null, UploadOwner::session(str_repeat('a', 64)), 'w2.pdf', 'pdf bytes');
        $folder = $this->item($request->folderId) ?? throw new \LogicException();
        $later = $this->upload('manager', $this->standard, 'later.txt', 'x');

        // The file goes first, so it has its own place in the trash.
        $this->files()->delete($manager, $file, Actor::cli());
        $this->sql("UPDATE items SET deleted_at = deleted_at - INTERVAL 1 MINUTE WHERE id = {$file->id}");
        $this->files()->delete($manager, $folder, Actor::cli());
        $this->files()->delete($manager, $later, Actor::cli());
        $this->sql('UPDATE items SET deleted_at = deleted_at - INTERVAL 40 DAY WHERE deleted_at IS NOT NULL');
        $trashed = $this->storageRoot . '/' . ($this->item($file->id)->storageKey ?? '?');
        $this->assertFileExists($trashed);

        $this->assertSame(3, $this->files()->purgeTrash());
        $this->assertNull($this->item($folder->id));
        $this->assertNull($this->item($later->id), 'the folder does not block the rest of the trash');
        $this->assertFileDoesNotExist($trashed);

        $request = $this->receiving()->findByUuid($request->uuid) ?? throw new \LogicException('the request is kept');
        $this->assertNull($request->folderId);
        $this->expectUserError('request.error.folder_gone', fn () => $this->receiving()
            ->startUpload($request, null, UploadOwner::session(str_repeat('b', 64)), 'a.txt', 1));

        $this->receiving()->extend($manager, $request, 5, Actor::cli());
        $request = $this->receiving()->findByUuid($request->uuid) ?? throw new \LogicException();
        $this->assertSame($request->folderId, $this->send($request, null, UploadOwner::session(str_repeat('b', 64)), 'a.txt', 'a')->parentId);
    }

    public function testUploadsComeFromIdentifiedPeopleUnlessAllowed(): void
    {
        $manager = $this->users['manager'];
        $service = $this->receiving();
        $result = $service->create($manager, $this->input([]), Actor::user($manager));
        $open = $result['request'];

        $this->app->settings->reset('uploads.identified_only');
        $this->assertSame(['guest', 'token'], $service->modes(), 'on by default');
        $this->expectUserError('request.error.identified_only', fn () => $service->create($manager, $this->input([]), Actor::user($manager)));
        $personal = $service->create($manager, $this->input(['mode' => 'token', 'emails' => 'a@example.org']), Actor::user($manager))['request'];
        $this->assertSame('token', $personal->mode);
        $service->extend($manager, $personal, 40, Actor::cli());

        // A link that was already out keeps working until it ends, but gets no more time.
        $this->assertNotNull($service->resolve($this->token((string) $result['publicUrl'])));
        $this->send($open, null, UploadOwner::session(str_repeat('a', 64)), 'a.txt', 'a');
        $this->expectUserError('request.error.identified_only', fn () => $service->extend($manager, $open, 40, Actor::cli()));
    }

    public function testEmailRecipientsConfirmACodeBeforeUploading(): void
    {
        $manager = $this->users['manager'];
        $links = $this->app->services->get(LinkService::class);
        $service = $this->receiving();
        $in = ['mode' => 'token', 'emails' => 'anna@example.org, bob@example.org', 'verify_email' => '1'];
        $request = $service->create($manager, $this->input($in), Actor::user($manager))['request'];
        $this->assertTrue($request->verifyEmail);
        [$anna, $bob] = $service->recipients($request);
        $session = $this->session();
        $code = function () use ($links, &$session, $anna): string {
            $links->sendVerifyCode($anna, $session);
            $this->assertSame('anna@example.org', $this->mail->last()->toEmail);
            preg_match('/\b\d{6}\b/', $this->mail->last()->text, $m);

            return $m[0] ?? '';
        };

        $this->assertSame('verify', $service->gate($request, $anna, null, $session));
        $this->assertSame('verify', $service->gate($request, $anna, $manager, $session), 'being signed in does not skip it');
        $good = $code();
        $this->assertTrue($links->isCodeSent($anna, $session));
        $this->assertSame('verify', $service->gate($request, $anna, null, $session), 'sending a code is not enough');
        $this->assertFalse($links->checkVerifyCode($anna, $good === '111111' ? '222222' : '111111', $session));
        $this->assertFalse($links->checkVerifyCode($bob, $good, $session), 'one person\'s code does not work for another');
        $this->assertTrue($links->checkVerifyCode($anna, $good, $session));
        $this->assertNull($service->gate($request, $anna, null, $session));
        $this->assertSame('verify', $service->gate($request, $bob, null, $session));
        $this->assertSame('verify', $service->gate($request, $anna, null, $this->session()), 'each browser confirms for itself');

        // Five wrong tries use a code up.
        $session = $this->session();
        $good = $code();
        for ($i = 0; $i < 5; $i++) {
            $links->checkVerifyCode($anna, '000', $session);
        }
        $this->assertFalse($links->checkVerifyCode($anna, $good, $session));

        // Not asked for, or meaningless for the kind of request.
        $plain = $service->create($manager, $this->input(['mode' => 'token', 'emails' => 'c@example.org']), Actor::user($manager))['request'];
        $this->assertNull($service->gate($plain, $service->recipients($plain)[0], null, $session));
        $public = $service->create($manager, $this->input(['verify_email' => '1']), Actor::user($manager))['request'];
        $this->assertFalse($public->verifyEmail);
    }

    public function testEmptyInboxFoldersAreCleanedUp(): void
    {
        $cleanup = $this->app->services->get(InboxCleanup::class);
        $manager = $this->users['manager'];
        $age = fn () => $this->sql('UPDATE items SET created_at = created_at - INTERVAL 8 DAY, updated_at = updated_at - INTERVAL 8 DAY');
        $gone = fn (Item $folder): bool => $this->item($folder->id)?->isDeleted() ?? true;

        $open = $this->receiving()->create($manager, $this->input(['title' => 'Open']), Actor::user($manager))['request'];
        $ended = $this->receiving()->create($manager, $this->input(['title' => 'Ended']), Actor::user($manager))['request'];
        $full = $this->receiving()->create($manager, $this->input(['title' => 'Full']), Actor::user($manager))['request'];
        $this->send($full, null, UploadOwner::session(str_repeat('a', 64)), 'a.txt', 'a');
        $this->receiving()->close($manager, $ended, Actor::cli());
        $this->receiving()->close($manager, $full, Actor::cli());

        $outer = $this->folder('manager', $this->inbox, 'Outer');
        $inner = $this->folder('manager', $this->inbox, 'Inner', $outer);
        $half = $this->folder('manager', $this->inbox, 'Half');
        $halfEmpty = $this->folder('manager', $this->inbox, 'Empty part', $half);
        $this->upload('manager', $this->inbox, 'b.txt', 'b', $half);
        $withTrash = $this->folder('manager', $this->inbox, 'With trash');
        $this->files()->delete($manager, $this->upload('manager', $this->inbox, 'c.txt', 'c', $withTrash), Actor::cli());
        $unknown = $this->folder('manager', $this->inbox, 'Unknown file');
        file_put_contents($this->storageRoot . '/' . $unknown->storageKey . '/dropped.bin', 'not indexed');
        $share = $this->folder('manager', $this->standard, 'Share space');

        $this->assertSame(0, $cleanup->trashEmptyFolders(), 'new folders stay');
        $age();
        $recent = $this->folder('manager', $this->inbox, 'Recent');
        $this->app->settings->set('items.empty_inbox_folder_days', 0);
        $this->assertSame(0, $cleanup->trashEmptyFolders(), 'turned off');
        $this->app->settings->set('items.empty_inbox_folder_days', 7);
        $this->assertSame(4, $cleanup->trashEmptyFolders());

        $endedFolder = $this->item($ended->folderId) ?? throw new \LogicException();
        foreach ([$endedFolder, $outer, $inner, $halfEmpty] as $folder) {
            $this->assertTrue($gone($folder), $folder->name);
        }
        $openFolder = $this->item($open->folderId) ?? throw new \LogicException();
        $fullFolder = $this->item($full->folderId) ?? throw new \LogicException();
        foreach ([$openFolder, $fullFolder, $half, $withTrash, $unknown, $share, $recent] as $folder) {
            $this->assertFalse($gone($folder), $folder->name);
        }

        // It is only in the trash, and a restored folder gets another week.
        $this->files()->restore($manager, $this->item($outer->id) ?? $outer, Actor::cli());
        $this->assertFalse($gone($inner));
        $this->assertSame(0, $cleanup->trashEmptyFolders());

        // Inboxes filled over SFTP are left alone.
        $age();
        $this->app->services->get(SpaceService::class)->setExternalUploads($this->inbox, true, Actor::cli());
        $this->assertSame(0, $cleanup->trashEmptyFolders());
    }

    public function testPublicRequestReceivesFilesIntoItsOwnFolder(): void
    {
        $creator = $this->users['owned_only'];
        $result = $this->receiving()->create($creator, $this->input([]), Actor::user($creator));
        $request = $result['request'];
        $this->assertNotNull($result['publicUrl']);

        $found = $this->receiving()->resolve($this->token((string) $result['publicUrl']));
        $this->assertNotNull($found);
        $this->assertSame($request->id, $found['request']->id);
        $this->assertNull($this->receiving()->gate($request, null, null, $this->session()));

        $owner = UploadOwner::session(str_repeat('a', 64));
        $item = $this->send($request, null, $owner, 'w2.pdf', 'pdf bytes');
        $this->assertSame($request->folderId, $item->parentId);
        $this->assertSame($creator->id, $item->receivedFor);
        $this->assertSame('pdf bytes', $this->read($item));

        // An owned-only requester sees what arrived for them; a colleague with the same role does not.
        $folder = $this->item($request->folderId);
        $this->assertNotNull($folder);
        $this->assertStringEndsWith(' Tax documents', $folder->name);
        $mine = $this->files()->listFolder($creator, $this->inbox, $folder);
        $this->assertSame(['w2.pdf'], array_map(static fn (Item $i): string => $i->name, $mine));
        try {
            $theirs = $this->files()->listFolder($this->users['owned_only2'], $this->inbox, $folder);
        } catch (UserError) {
            $theirs = [];
        }
        $this->assertSame([], $theirs);

        // Finishing the visit sends a receipt with checksums and tells the requester.
        $this->assertSame(1, $this->receiving()->finishVisit($request, 'sender@example.org', [$item->uuid]));
        $this->app->services->get(Mailer::class)->processQueue();
        $subjects = array_map(static fn ($m): string => $m->subject, $this->mail->sent);
        $this->assertCount(2, $this->mail->sent, implode(' | ', $subjects));
        $this->assertStringContainsString((string) $item->sha256, $this->mail->sent[0]->text);
        $this->assertStringContainsString('w2.pdf', $this->mail->sent[1]->text);
        $this->assertSame(0, $this->receiving()->notifyPending(), 'already notified');
    }

    public function testLimitsAndFileTypesAreEnforced(): void
    {
        $creator = $this->users['contributor'];
        $request = $this->receiving()->create($creator, $this->input([
            'max_files' => '1', 'extensions' => '.PDF, docx',
        ]), Actor::user($creator))['request'];
        $this->assertSame(['pdf', 'docx'], $request->extensions);

        $owner = UploadOwner::session(str_repeat('b', 64));
        $this->expectUserError('request.error.extension', fn () => $this->receiving()->startUpload($request, null, $owner, 'run.exe', 3));
        $this->send($request, null, $owner, 'a.pdf', 'one');
        $this->expectUserError('request.error.max_files', fn () => $this->receiving()->startUpload($request, null, $owner, 'b.pdf', 3));

        $this->expectUserError('request.error.extension_format', fn () => $this->receiving()->create($creator, $this->input([
            'extensions' => 'pdf; rm -rf',
        ]), Actor::user($creator)));
    }

    public function testUploadsBelongToTheBrowserThatStartedThem(): void
    {
        $creator = $this->users['contributor'];
        $request = $this->receiving()->create($creator, $this->input([]), Actor::user($creator))['request'];
        $mine = UploadOwner::session(str_repeat('c', 64));
        $theirs = UploadOwner::session(str_repeat('d', 64));
        $start = $this->receiving()->startUpload($request, null, $mine, 'x.txt', 3);

        $uploads = $this->app->services->get(UploadService::class);
        $this->expectUserError('upload.error.expired', fn () => $uploads->append($theirs, $start['upload'], 0, $this->stream('abc')));
        $this->assertSame(3, $uploads->append($mine, $start['upload'], 0, $this->stream('abc')));
    }

    public function testTokenRequestsEmailEachPersonAndCloseCleanly(): void
    {
        $creator = $this->users['contributor'];
        $request = $this->receiving()->create($creator, $this->input([
            'mode' => 'token', 'emails' => 'anna@example.com, bob@example.org',
        ]), Actor::user($creator))['request'];
        $this->app->services->get(Mailer::class)->processQueue();
        $this->assertCount(2, $this->mail->sent);

        $recipients = $this->receiving()->recipients($request);
        $url = $this->receiving()->urlFor($request, $recipients[0]);
        $this->assertNotNull($url);
        $this->assertStringContainsString($this->token($url), $this->mail->sent[0]->text . $this->mail->sent[1]->text);
        $found = $this->receiving()->resolve($this->token($url));
        $this->assertSame($recipients[0]['id'], $found['recipient']['id'] ?? null);

        $this->receiving()->close($creator, $request, Actor::user($creator));
        $closed = $this->receiving()->findByUuid($request->uuid);
        $this->assertNotNull($closed);
        $this->assertSame('gone', $this->receiving()->gate($closed, $found['recipient'] ?? null, null, $this->session()));
        $this->assertNull($this->receiving()->urlFor($closed, $recipients[0]));
    }

    public function testSensitiveInboxNeedsNamedGuestsAndOnlyInboxesTakeRequests(): void
    {
        $creator = $this->users['contributor'];
        $this->expectUserError('request.error.sensitive_needs_guest', fn () => $this->receiving()->create($creator, $this->input([
            'space' => $this->sensitiveInbox->uuid, 'mode' => 'public',
        ]), Actor::user($creator)));
        $this->expectUserError('request.error.inbox', fn () => $this->receiving()->create($creator, $this->input([
            'space' => $this->standard->uuid,
        ]), Actor::user($creator)));
        $viewer = $this->users['viewer'];
        $this->expectUserError('request.error.inbox', fn () => $this->receiving()->create($viewer, $this->input([]), Actor::user($viewer)));
        $this->assertSame([], $this->receiving()->inboxesFor($this->users['outsider']));
    }
}

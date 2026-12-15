<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Sharing\AddressBook;
use Kneppetelt\Sharing\GuestService;
use Kneppetelt\Sharing\LinkService;
use Kneppetelt\Sharing\RecipientListService;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Web\FileResponse;

final class SharingTest extends FilesTestCase
{
    /**
     * The share form's input, with defaults.
     *
     * @param array<string, string|bool> $o
     * @return array{mode: string, title: string, message: string, expires_days: string, max_total: string,
     *     max_per_window: string, window_hours: string, max_per_recipient: string, verify_email: bool,
     *     passphrase: string, notify: bool, emails: string, recipient_list: string, users: string, guest_lists: list<string>}
     */
    private function input(array $o): array
    {
        $s = static fn (string $k, string $d = ''): string => (string) ($o[$k] ?? $d);

        return [
            'mode' => $s('mode', 'token'), 'title' => $s('title', 'Files'), 'message' => $s('message'),
            'expires_days' => $s('expires_days'), 'max_total' => $s('max_total'), 'max_per_window' => $s('max_per_window'),
            'window_hours' => $s('window_hours'), 'max_per_recipient' => $s('max_per_recipient'),
            'verify_email' => (bool) ($o['verify_email'] ?? false), 'passphrase' => $s('passphrase'),
            'notify' => (bool) ($o['notify'] ?? false),
            'emails' => $s('emails'), 'recipient_list' => $s('recipient_list'), 'users' => $s('users'), 'guest_lists' => [],
        ];
    }

    private function links(): LinkService
    {
        return $this->app->services->get(LinkService::class);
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

    public function testTokenLinkSendsPersonalLinksAndEnforcesLimits(): void
    {
        $file = $this->upload('contributor', $this->standard, 'price.txt', 'prices');
        $user = $this->users['contributor'];
        $result = $this->links()->create($user, [$file], $this->input([
            'emails' => 'Anna@Example.com, bob@example.org; anna@example.com', 'max_per_recipient' => '1', 'title' => 'Prices',
        ]), Actor::user($user));
        $link = $result['link'];

        $recipients = $this->links()->recipients($link);
        $this->assertCount(2, $recipients, 'duplicates removed, addresses lower-cased');
        $this->app->services->get(\Kneppetelt\Mail\Mailer::class)->processQueue();
        $this->assertCount(2, $this->mail->sent);
        $this->assertStringContainsString('price.txt', $this->mail->sent[0]->text);

        $url = $this->links()->urlFor($link, $recipients[0]);
        $this->assertNotNull($url);
        $found = $this->links()->resolve($this->token($url));
        $this->assertNotNull($found);
        $this->assertSame($link->id, $found['link']->id);

        $request = $this->request();
        $event = $this->links()->startDownload($link, $found['recipient'], $file, $request);
        $this->links()->finishDownload($event, true, 6, $link, $found['recipient'], $file);
        $this->expectUserError('share.error.limit', fn () => $this->links()->startDownload($link, $found['recipient'], $file, $request));

        // The other recipient still has their own allowance.
        $other = $this->links()->resolve($this->token((string) $this->links()->urlFor($link, $recipients[1])));
        $this->assertGreaterThan(0, $this->links()->startDownload($link, $other['recipient'] ?? null, $file, $request));
    }

    public function testAbortedDownloadsDoNotCount(): void
    {
        $file = $this->upload('contributor', $this->standard, 'a.txt', 'aaaa');
        $user = $this->users['contributor'];
        $link = $this->links()->create($user, [$file], $this->input(['mode' => 'public', 'max_total' => '1']), Actor::user($user))['link'];

        $event = $this->links()->startDownload($link, null, $file, $this->request());
        $this->links()->finishDownload($event, false, 2, $link, null, $file);
        $event = $this->links()->startDownload($link, null, $file, $this->request());
        $this->links()->finishDownload($event, true, 4, $link, null, $file);

        $after = $this->links()->find($link->id);
        $this->assertSame('limit_reached', $after?->endedReason);
        $this->assertNull($this->links()->urlFor($after), 'the token copy is erased when a link ends');
    }

    public function testStreamedDownloadReportsCompletion(): void
    {
        $file = $this->upload('contributor', $this->standard, 'stream.txt', 'streamed content');
        $result = null;
        $response = FileResponse::build(
            new Request('GET', '/x', [], [], ['REMOTE_ADDR' => '203.0.113.1']),
            $this->files(),
            $file,
            null,
            static function (bool $completed, int $bytes) use (&$result): void {
                $result = [$completed, $bytes];
            },
        );

        ob_start();
        $response->writeBody();
        $body = (string) ob_get_clean();

        $this->assertSame('streamed content', $body);
        $this->assertSame([true, 16], $result);
        $this->assertStringStartsWith('attachment;', (string) $response->header('Content-Disposition'));
    }

    public function testSensitiveFilesNeedGuestModeAndStricterLimits(): void
    {
        $secret = $this->upload('contributor', $this->sensitive, 'secret.txt', 's');
        $user = $this->users['contributor'];
        $actor = Actor::user($user);

        $this->expectUserError('share.error.sensitive_needs_guest', fn () => $this->links()->create($user, [$secret], $this->input([
            'emails' => 'x@example.com',
        ]), $actor));
        $this->expectUserError('share.error.days', fn () => $this->links()->create($user, [$secret], $this->input([
            'mode' => 'guest', 'users' => 'viewer@example.test', 'expires_days' => '31',
        ]), $actor));

        $link = $this->links()->create($user, [$secret], $this->input([
            'mode' => 'guest', 'users' => 'viewer@example.test', 'max_per_recipient' => '50', 'title' => 'Secret title',
        ]), $actor)['link'];
        $this->assertSame('sensitive', $link->classification);
        $this->assertSame(5, $link->maxPerRecipient, 'capped at the sensitive maximum');

        $this->app->services->get(\Kneppetelt\Mail\Mailer::class)->processQueue();
        $this->assertStringNotContainsString('secret.txt', $this->mail->last()->text);
        $this->assertStringNotContainsString('Secret title', $this->mail->last()->text);
    }

    public function testGuestModeRequiresTheRightAccount(): void
    {
        $file = $this->upload('contributor', $this->standard, 'g.txt', 'g');
        $user = $this->users['contributor'];
        $guestInput = $this->input(['mode' => 'guest', 'users' => 'viewer@example.test']);
        $link = $this->links()->create($user, [$file], $guestInput, Actor::user($user))['link'];
        $recipient = $this->links()->recipients($link)[0];
        $session = $this->session();

        $this->assertSame('login', $this->links()->gate($link, $recipient, null, $session));
        $this->assertSame('wrong_account', $this->links()->gate($link, $recipient, $this->users['manager'], $session));
        $this->assertNull($this->links()->gate($link, $recipient, $this->users['viewer'], $session));
        $this->assertCount(1, $this->links()->sharedWith($this->users['viewer']));

        $this->expectUserError('share.error.no_account', fn () => $this->links()->create($user, [$file], $this->input([
            'mode' => 'guest', 'users' => 'nobody@example.test',
        ]), Actor::user($user)));
    }

    public function testFileChangesEndLinks(): void
    {
        $user = $this->users['contributor'];
        $actor = Actor::user($user);
        $a = $this->upload('contributor', $this->standard, 'a.txt', 'a');
        $b = $this->upload('contributor', $this->standard, 'b.txt', 'b');
        $both = $this->links()->create($user, [$a, $b], $this->input(['mode' => 'public']), $actor)['link'];
        $guest = $this->links()->create($user, [$b], $this->input(['mode' => 'guest', 'users' => 'viewer@example.test']), $actor)['link'];

        $this->files()->delete($user, $a, $actor);
        $this->assertNull($this->links()->find($both->id)?->endedReason, 'one file left: the link continues');
        $this->assertCount(1, $this->links()->items($both));

        $this->files()->setClassification($user, $b, true, '', $actor);
        $this->assertSame('items_removed', $this->links()->find($both->id)?->endedReason, 'public link ends when its file becomes sensitive');
        $this->assertNull($this->links()->find($guest->id)?->endedReason, 'guest links may carry sensitive files');
    }

    public function testOnlyAllowedPeopleCanShareAndManage(): void
    {
        $file = $this->upload('contributor', $this->standard, 'm.txt', 'm');
        $this->expectUserError('files.error.forbidden', fn () => $this->links()->create(
            $this->users['viewer'],
            [$file],
            $this->input(['emails' => 'x@example.com']),
            Actor::user($this->users['viewer']),
        ));

        $link = $this->links()->create($this->users['contributor'], [$file], $this->input(['emails' => 'x@example.com']), Actor::cli())['link'];
        $this->assertTrue($this->links()->canManage($this->users['manager'], $link));
        $this->assertFalse($this->links()->canManage($this->users['viewer'], $link));
        $this->expectUserError('files.error.forbidden', fn () => $this->links()->revoke($this->users['viewer'], $link, Actor::cli()));
    }

    public function testGuestsAndListsAreScopedToTheirGroup(): void
    {
        $guests = $this->app->services->get(GuestService::class);
        $group = $guests->manageableGroups($this->users['manager'])[0];
        $this->assertSame([], $guests->manageableGroups($this->users['contributor']), 'contributors cannot create guests (decision 7)');

        $guest = $guests->create($this->users['manager'], 'client@example.net', 'Client', $group['uuid'], Actor::cli());
        $this->assertTrue($guest->isGuest());
        $this->assertSame('invited', $guest->status);
        $this->assertTrue($guests->canManage($this->users['manager'], $guest));
        $this->assertFalse($guests->canManage($this->users['contributor'], $guest));

        $guests->createList($this->users['manager'], $group['uuid'], 'Client A', Actor::cli());
        $list = $guests->lists($this->users['manager'])[0];
        $guests->addToList($this->users['manager'], $list['uuid'], 'client@example.net', Actor::cli());
        $manager = $this->users['manager'];
        $listUuid = $list['uuid'];
        $this->expectUserError('guest.error.not_group_guest', fn () => $guests->addToList($manager, $listUuid, 'viewer@example.test', Actor::cli()));
        $this->assertCount(1, $guests->lists($this->users['manager'])[0]['members']);
        $this->assertSame('client@example.net', $this->app->services->get(UserRepository::class)->findByUuid($guest->uuid)?->email);
    }

    public function testASharerSharesFilesButChangesNothing(): void
    {
        $sharer = $this->users['sharer'];
        $actor = Actor::user($sharer);
        $file = $this->upload('contributor', $this->standard, 'offer.pdf', 'offer');
        $in = $this->input(['emails' => 'client@example.net']);

        $this->expectUserError('files.error.forbidden', fn () => $this->links()->create($this->users['viewer'], [$file], $in, Actor::cli()));
        $link = $this->links()->create($sharer, [$file], $in, $actor)['link'];
        $this->assertTrue($this->links()->canManage($sharer, $link));
        $theirs = $this->links()->create($this->users['contributor'], [$file], $in, Actor::cli())['link'];
        $this->assertFalse($this->links()->canManage($sharer, $theirs), 'only their own links');

        // Sensitive files keep their stricter rules.
        $secret = $this->upload('contributor', $this->sensitive, 'secret.pdf', 'secret');
        $this->expectUserError('share.error.sensitive_needs_guest', fn () => $this->links()->create($sharer, [$secret], $in, $actor));

        $this->expectUserError('files.error.forbidden', fn () => $this->files()->delete($sharer, $file, $actor));
        $this->expectUserError('files.error.forbidden', fn () => $this->files()->rename($sharer, $file, 'x.pdf', $actor));
        $this->expectUserError('files.error.forbidden', fn () => $this->upload('sharer', $this->standard, 'x.txt', 'x'));
    }

    public function testAddressSuggestionsShowOnlyWhatThePersonMayKnow(): void
    {
        $cli = Actor::cli();
        $book = $this->app->services->get(AddressBook::class);
        $guests = $this->app->services->get(GuestService::class);
        $users = $this->app->services->get(UserRepository::class);
        $lists = $this->app->services->get(RecipientListService::class);
        ['manager' => $manager, 'contributor' => $contributor, 'outsider' => $outsider, 'admin' => $admin] = $this->users;
        $emails = static fn (User $u, string $for, string $q, string $list = ''): array => array_column($book->suggest($u, $for, $q, $list), 'email');

        $team = $guests->manageableGroups($manager)[0];
        $guest = $guests->create($manager, 'zoe@client.net', 'Zoe Client', $team['uuid'], $cli);
        $users->insert('zed@example.test', 'Zed Emergency', 'admin', 'active', true);
        $gone = $users->insert('zack@example.test', 'Zack Gone', 'staff', 'active');
        $users->update($gone->id, ['status' => 'disabled']);
        $users->insert('zara@example.test', 'Zara Staff', 'staff', 'active');
        $uuid = $lists->create($manager, 'News', $cli);
        $lists->import($manager, $lists->find($uuid) ?? [], "zelda@news.org,Zelda\nzoe@client.net", $cli);

        // People with accounts: staff for everyone, guests only for their group's members.
        $this->assertSame(['zara@example.test'], $emails($contributor, 'accounts', 'ZAR'));
        $this->assertSame(['zoe@client.net'], $emails($contributor, 'accounts', 'zo'));
        $this->assertSame([], $emails($outsider, 'accounts', 'zo'), 'not a member of the guest\'s group');
        $this->assertSame(['zoe@client.net'], $emails($admin, 'accounts', 'zo'));
        $this->assertSame([], $emails($admin, 'staff', 'zed'), 'emergency accounts stay out of sight');
        $this->assertSame([], $emails($admin, 'staff', 'zack'), 'disabled');
        $this->assertSame([], $emails($contributor, 'accounts', 'contributor'), 'not yourself');

        // Addresses: shared lists for all staff, and what they used themselves.
        $this->assertSame(['zelda@news.org'], $emails($outsider, 'emails', 'zel'));
        $this->assertSame([], $emails($outsider, 'emails', 'zara'), 'staff are for fields that need an account');
        $file = $this->upload('contributor', $this->standard, 'a.txt', 'a');
        $this->links()->create($contributor, [$file], $this->input(['emails' => 'quinn@used.org']), $cli);
        $this->assertSame(['quinn@used.org'], $emails($contributor, 'emails', 'quinn'));
        $this->assertSame([], $emails($manager, 'emails', 'quinn'), 'used by someone else');
        $this->assertSame([['email' => 'zoe@client.net', 'name' => 'Zoe Client']], $book->suggest($contributor, 'emails', 'zoe'), 'once');

        // Matching: by name, the start of a word first, and no wildcards.
        $this->assertSame(['zoe@client.net'], $emails($manager, 'accounts', 'client'));
        $users->insert('anna@zara-shop.test', 'Anna', 'staff', 'active');
        $this->assertSame(['zara@example.test', 'anna@zara-shop.test'], $emails($manager, 'staff', 'zara'));
        $this->assertSame([], $emails($manager, 'staff', '%%'));
        $this->assertSame([], $emails($manager, 'staff', 'z'), 'too short');

        // Guest lists: only for those who manage them, and not who is on them already.
        $guests->createList($manager, $team['uuid'], 'Client', $cli);
        $list = $guests->lists($manager)[0]['uuid'];
        $this->assertSame(['zoe@client.net'], $emails($manager, 'guests', 'zoe', $list));
        $this->expectUserError('files.error.forbidden', fn () => $book->suggest($contributor, 'guests', 'zoe', $list));
        $guests->addToList($manager, $list, 'zoe@client.net', $cli);
        $this->assertSame([], $emails($manager, 'guests', 'zoe', $list));

        $users->update($guest->id, ['status' => 'active']);
        $active = $users->find($guest->id) ?? throw new \LogicException();
        $this->expectUserError('files.error.forbidden', fn () => $book->suggest($active, 'accounts', 'zara'));
    }

    public function testGuestsCanMoveToAnotherGroup(): void
    {
        $guests = $this->app->services->get(GuestService::class);
        $groups = $this->app->services->get(GroupService::class);
        $users = $this->app->services->get(UserRepository::class);
        $manager = $this->users['manager'];
        $admin = $this->users['admin'];
        $cli = Actor::cli();
        $team = $guests->manageableGroups($manager)[0];
        $sales = $groups->create('Sales', '', $cli);
        $find = static fn (): User => $users->findByEmail('client@example.net') ?? throw new \LogicException();

        $guests->create($manager, 'client@example.net', 'Client', $team['uuid'], $cli);
        $guests->createList($manager, $team['uuid'], 'Client A', $cli);
        $guests->addToList($manager, $guests->lists($manager)[0]['uuid'], 'client@example.net', $cli);

        $this->expectUserError('group.error.has_guests', fn () => $groups->delete($team, $cli));
        $this->expectUserError('files.error.forbidden', fn () => $guests->move($manager, $find(), $sales['uuid'], $cli));
        $this->expectUserError('files.error.forbidden', fn () => $guests->move($this->users['contributor'], $find(), $team['uuid'], $cli));

        $groups->setMember($admin, $sales, 'manager@example.test', 'manager', $cli);
        $guests->move($manager, $find(), $sales['uuid'], $cli);
        $this->assertSame($sales['id'], $find()->sponsorGroupId);
        $this->assertSame('Sales', $guests->guests($manager)[0]['group']);
        $this->assertSame([], $guests->lists($manager)[0]['members'], 'the list belongs to the old group');
        $groups->delete($team, $cli);

        // Guests orphaned by an older version still show for admins, who can move them.
        $this->app->db?->execute('DELETE FROM user_groups WHERE id = ?', [$sales['id']]);
        $this->assertNull($guests->guests($admin)[0]['group']);
        $new = $groups->create('New', '', $cli);
        $guests->move($admin, $find(), $new['uuid'], $cli);
        $this->assertSame('New', $guests->guests($admin)[0]['group']);
    }

    public function testRecipientListImport(): void
    {
        $lists = $this->app->services->get(RecipientListService::class);
        $uuid = $lists->create($this->users['contributor'], 'Newsletter', Actor::cli());
        $list = $lists->find($uuid) ?? [];
        $csv = "\xEF\xBB\xBFemail,name\nAnna@Example.com,Anna\nbob@example.org;Bob\nanna@example.com";
        $added = $lists->import($this->users['contributor'], $list, $csv, Actor::cli());

        $this->assertSame(2, $added);
        $this->expectUserError('list.error.line', fn () => RecipientListService::parse("ok@example.com\nnot-an-address"));
        $this->expectUserError('files.error.forbidden', fn () => $lists->import($this->users['viewer'], $list, 'x@example.com', Actor::cli()));
    }
}

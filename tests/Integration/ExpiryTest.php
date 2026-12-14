<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\ExpiryService;
use Kneppetelt\Files\Item;
use Kneppetelt\Files\ItemRepository;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Sharing\LinkService;

final class ExpiryTest extends FilesTestCase
{
    private function expiry(): ExpiryService
    {
        return $this->app->services->get(ExpiryService::class);
    }

    private function fresh(Item $item): Item
    {
        return $this->app->services->get(ItemRepository::class)->find($item->id) ?? throw new \RuntimeException('gone');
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

    public function testNewFilesGetTheSiteOrSpaceDefault(): void
    {
        $file = $this->upload('contributor', $this->standard, 'a.txt', 'a');
        $this->assertNotNull($file->expiresAt);
        $days = (strtotime($file->expiresAt . ' UTC') - time()) / 86400;
        $this->assertEqualsWithDelta(60, $days, 0.1);

        // A space can keep its files forever (0), or use its own number of days.
        $this->app->services->get(SpaceService::class)->update($this->standard, [
            'name' => $this->standard->name, 'description' => '', 'classification' => 'standard', 'quota_gb' => '1',
            'reason' => '', 'expiry_days' => '0',
        ], Actor::cli());
        $this->standard = $this->app->services->get(SpaceRepository::class)->find($this->standard->id) ?? $this->standard;
        $this->assertNull($this->upload('contributor', $this->standard, 'b.txt', 'b')->expiresAt);
    }

    public function testWhoMayChangeExpiry(): void
    {
        $mine = $this->upload('owned_only', $this->standard, 'mine.txt', 'm');
        $theirs = $this->upload('contributor', $this->standard, 'theirs.txt', 't');
        $date = gmdate('Y-m-d', time() + 10 * 86400);

        $this->expiry()->setExpiry($this->users['owned_only'], $mine, null, Actor::cli());
        $this->assertNull($this->fresh($mine)->expiresAt);
        $ownedOnly = $this->users['owned_only'];
        $this->expectUserError('files.error.forbidden', fn () => $this->expiry()->setExpiry($ownedOnly, $theirs, null, Actor::cli()));
        $this->expectUserError('files.error.forbidden', fn () => $this->expiry()->setExpiry($this->users['viewer'], $theirs, $date, Actor::cli()));
        $contributor = $this->users['contributor'];
        $this->expectUserError('files.error.expiry_date', fn () => $this->expiry()->setExpiry($contributor, $theirs, '2001-01-01', Actor::cli()));

        // A contributor may change any file's date, and may set their own file to "never".
        $this->expiry()->setExpiry($this->users['contributor'], $theirs, $date, Actor::cli());
        $this->assertSame($date . ' 23:59:59', $this->fresh($theirs)->expiresAt);

        // Giving a date to someone else's "never" file (Own files only's, here) needs a manager.
        $this->expectUserError(
            'files.error.expiry_needs_manager',
            fn () => $this->expiry()->setExpiry($this->users['contributor'], $this->fresh($mine), $date, Actor::cli()),
        );
        $this->expiry()->setExpiry($this->users['manager'], $this->fresh($mine), $date, Actor::cli());
        $this->assertSame($date . ' 23:59:59', $this->fresh($mine)->expiresAt);
    }

    public function testExpiredFilesGoToTheTrashAndTheirLinksEnd(): void
    {
        $file = $this->upload('contributor', $this->standard, 'old.txt', 'old');
        $keep = $this->upload('contributor', $this->standard, 'keep.txt', 'keep');
        $user = $this->users['contributor'];
        $link = $this->app->services->get(LinkService::class)->create($user, [$file], [
            'mode' => 'public', 'title' => 'Old', 'message' => '', 'expires_days' => '', 'max_total' => '', 'max_per_window' => '',
            'window_hours' => '', 'max_per_recipient' => '', 'verify_email' => false, 'passphrase' => '', 'notify' => false,
            'emails' => '', 'recipient_list' => '', 'users' => '', 'guest_lists' => [],
        ], Actor::user($user))['link'];
        $this->app->db?->execute('UPDATE items SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ?', [$file->id]);

        $this->assertSame(1, $this->expiry()->expireDue());
        $this->assertTrue($this->fresh($file)->isDeleted());
        $this->assertFalse($this->fresh($keep)->isDeleted());
        $this->assertSame('items_removed', $this->app->services->get(LinkService::class)->find($link->id)?->endedReason);

        // Restored from the trash: a fresh period, so the next run does not take it again.
        $this->files()->restore($user, $this->fresh($file), Actor::user($user));
        $this->assertSame(0, $this->expiry()->expireDue());
        $this->assertGreaterThan(time(), strtotime((string) $this->fresh($file)->expiresAt . ' UTC'));
    }

    public function testWarningsGoOnceToTheUploaderWithoutNamingSensitiveFiles(): void
    {
        $plain = $this->upload('contributor', $this->standard, 'report.pdf', 'r');
        $secret = $this->upload('contributor', $this->sensitive, 'salaries.xlsx', 's');
        $this->app->db?->execute('UPDATE items SET expires_at = UTC_TIMESTAMP() + INTERVAL 3 DAY WHERE id IN (?, ?)', [$plain->id, $secret->id]);

        $this->assertSame(1, $this->expiry()->warnExpiring());
        $this->assertSame(0, $this->expiry()->warnExpiring(), 'warned once');
        $this->app->services->get(Mailer::class)->processQueue();
        $mail = $this->mail->last();
        $this->assertSame('contributor@example.test', $mail->toEmail);
        $this->assertStringContainsString('report.pdf', $mail->text);
        $this->assertStringNotContainsString('salaries', $mail->text);
        $this->assertStringContainsString('1 sensitive file', $mail->text);
    }
}

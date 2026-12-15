<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\Policy;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Groups\GroupService;

/** Every row of the permission matrix in Files\Policy, against the database. */
final class PolicyMatrixTest extends FilesTestCase
{
    public function testMatrix(): void
    {
        $policy = $this->app->services->get(Policy::class);
        $own = $this->upload('owned_only', $this->standard, 'own.txt', 'mine');
        $other = $this->upload('contributor', $this->standard, 'other.txt', 'theirs');

        // [action, item (own|other|none)] => roles allowed
        $matrix = [
            [Policy::VIEW, 'other', ['admin', 'manager', 'contributor', 'sharer', 'viewer']],
            [Policy::VIEW, 'own', ['admin', 'manager', 'contributor', 'sharer', 'viewer', 'owned_only']],
            [Policy::LIST, 'none', ['admin', 'manager', 'contributor', 'sharer', 'viewer', 'owned_only']],
            [Policy::UPLOAD, 'none', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::MODIFY, 'other', ['admin', 'manager', 'contributor']],
            [Policy::MODIFY, 'own', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::RAISE, 'own', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::RAISE, 'other', ['admin', 'manager', 'contributor']],
            [Policy::LOWER, 'other', ['admin', 'manager']],
            [Policy::LOWER, 'own', ['admin', 'manager']],
            [Policy::TRASH, 'none', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::SHARE, 'other', ['admin', 'manager', 'contributor', 'sharer']],
            [Policy::SHARE, 'own', ['admin', 'manager', 'contributor', 'sharer', 'owned_only']],
            [Policy::MANAGE_LINKS, 'none', ['admin', 'manager']],
        ];

        foreach ($matrix as [$action, $which, $allowed]) {
            $item = match ($which) {
                'own' => $own,
                'other' => $other,
                default => null,
            };
            foreach (['admin', 'manager', 'contributor', 'sharer', 'viewer', 'owned_only', 'outsider'] as $role) {
                $this->assertSame(
                    in_array($role, $allowed, true),
                    $policy->can($this->users[$role], $action, $this->standard, $item),
                    "{$role} / {$action} / {$which}",
                );
            }
        }
    }

    public function testTheStrongestRoleWins(): void
    {
        $cli = Actor::cli();
        $groups = $this->app->services->get(GroupService::class);
        $spaces = $this->app->services->get(SpaceService::class);
        $other = $this->upload('contributor', $this->standard, 'other.txt', 'theirs');
        $viewer = $this->users['viewer'];
        $policy = fn (): Policy => new Policy($this->app->db ?? throw new \LogicException());

        $extra = $groups->create('Extra', '', $cli);
        $groups->setMember($this->users['admin'], $extra, 'viewer@example.test', 'member', $cli);
        $this->assertSame(['viewer'], $policy()->roles($viewer, $this->standard));

        $spaces->grant($this->standard, $extra['uuid'], 'contributor', $cli);
        $this->assertSame(['contributor'], $policy()->roles($viewer, $this->standard), 'viewer in one group, contributor in another');
        $this->assertTrue($policy()->can($viewer, Policy::MODIFY, $this->standard, $other));
        $this->assertSame(['viewer'], $policy()->roles($viewer, $this->sensitive), 'the role is per space');

        $spaces->grant($this->standard, $extra['uuid'], 'manager', $cli);
        $this->assertSame(['manager'], $policy()->roles($viewer, $this->standard), 'granting again changes the role');
        $this->assertTrue($policy()->can($viewer, Policy::LOWER, $this->standard, $other));
        $listed = array_column($this->app->services->get(SpaceRepository::class)->accessibleBy($viewer), 'roles');
        $this->assertSame([['viewer'], ['manager']], $listed, 'the start page shows the same');

        // A weaker role never takes anything away.
        $spaces->grant($this->standard, $extra['uuid'], 'owned_only', $cli);
        $groups->setMember($this->users['admin'], $extra, 'contributor@example.test', 'member', $cli);
        $this->assertSame(['contributor'], $policy()->roles($this->users['contributor'], $this->standard));

        $this->assertSame(['sharer'], Policy::effective(['viewer', 'sharer']));
        $this->assertSame(['contributor'], Policy::effective(['sharer', 'contributor']));
        $this->assertSame(['sharer', 'owned_only'], Policy::effective(['owned_only', 'viewer', 'sharer']));

        // Neither of these includes the other: someone with both keeps both.
        $this->assertSame(['viewer', 'owned_only'], $policy()->roles($viewer, $this->standard));
        $this->assertTrue($policy()->can($viewer, Policy::VIEW, $this->standard, $other));
        $this->assertTrue($policy()->can($viewer, Policy::UPLOAD, $this->standard));
        $this->assertFalse($policy()->can($viewer, Policy::MODIFY, $this->standard, $other));

        $this->expectUserError('group.error.role', fn () => $spaces->grant($this->standard, $extra['uuid'], 'member', $cli));
    }

    public function testManagingAGroupGivesNoRightsToFiles(): void
    {
        $cli = Actor::cli();
        $groups = $this->app->services->get(GroupService::class);
        $group = $groups->create('Readers', '', $cli);
        $groups->setMember($this->users['admin'], $group, 'outsider@example.test', 'manager', $cli);
        $this->app->services->get(SpaceService::class)->grant($this->standard, $group['uuid'], 'viewer', $cli);

        $policy = new Policy($this->app->db ?? throw new \LogicException());
        $this->assertSame(['viewer'], $policy->roles($this->users['outsider'], $this->standard));
        $this->assertTrue($groups->canManage($this->users['outsider'], $group));
        $managers = array_column($this->app->services->get(SpaceRepository::class)->managers($this->standard), 'email');
        $this->assertSame(['manager@example.test'], $managers, 'space notices go to people with the manager role in it');
        $this->expectUserError('group.error.role', fn () => $groups->setMember($this->users['admin'], $group, 'viewer@example.test', 'viewer', $cli));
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
}

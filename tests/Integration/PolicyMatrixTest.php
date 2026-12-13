<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Files\Policy;

/** Every row of the permission matrix in docs/plan/04-auth-and-access.md, against the database. */
final class PolicyMatrixTest extends FilesTestCase
{
    public function testMatrix(): void
    {
        $policy = $this->app->services->get(Policy::class);
        $own = $this->upload('owned_only', $this->standard, 'own.txt', 'mine');
        $other = $this->upload('contributor', $this->standard, 'other.txt', 'theirs');

        // [action, item (own|other|none)] => roles allowed
        $matrix = [
            [Policy::VIEW, 'other', ['admin', 'manager', 'contributor', 'viewer']],
            [Policy::VIEW, 'own', ['admin', 'manager', 'contributor', 'viewer', 'owned_only']],
            [Policy::LIST, 'none', ['admin', 'manager', 'contributor', 'viewer', 'owned_only']],
            [Policy::UPLOAD, 'none', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::MODIFY, 'other', ['admin', 'manager', 'contributor']],
            [Policy::MODIFY, 'own', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::RAISE, 'own', ['admin', 'manager', 'contributor', 'owned_only']],
            [Policy::RAISE, 'other', ['admin', 'manager', 'contributor']],
            [Policy::LOWER, 'other', ['admin', 'manager']],
            [Policy::LOWER, 'own', ['admin', 'manager']],
            [Policy::TRASH, 'none', ['admin', 'manager', 'contributor', 'owned_only']],
        ];

        foreach ($matrix as [$action, $which, $allowed]) {
            $item = match ($which) {
                'own' => $own,
                'other' => $other,
                default => null,
            };
            foreach (['admin', 'manager', 'contributor', 'viewer', 'owned_only', 'outsider'] as $role) {
                $this->assertSame(
                    in_array($role, $allowed, true),
                    $policy->can($this->users[$role], $action, $this->standard, $item),
                    "{$role} / {$action} / {$which}",
                );
            }
        }
    }

    public function testRolesAddUpAcrossGroups(): void
    {
        $cli = \Kneppetelt\Audit\Actor::cli();
        $groups = $this->app->services->get(\Kneppetelt\Groups\GroupService::class);
        $extra = $groups->create('Readers', '', $cli);
        $groups->setMember($this->users['admin'], $extra, 'owned_only@example.test', 'viewer', $cli);
        $this->app->services->get(\Kneppetelt\Files\SpaceService::class)->grant($this->standard, $extra['uuid'], $cli);

        $other = $this->upload('contributor', $this->standard, 'other.txt', 'theirs');
        $policy = new Policy($this->app->db ?? throw new \LogicException());

        $this->assertTrue($policy->can($this->users['owned_only'], Policy::VIEW, $this->standard, $other), 'viewer role from the second group');
        $this->assertFalse($policy->can($this->users['owned_only'], Policy::MODIFY, $this->standard, $other));
    }
}

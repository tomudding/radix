<?php

declare(strict_types=1);

namespace App\Tests\Entity\User;

use App\Entity\Decision\Member;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Entity\User\Group;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The group entity's membership and sync state: a membership is added once and only once,
 * removing a member who is not in the group is a no-op, and the SCIM id and timestamp travel
 * together on a successful push.
 */
#[CoversClass(Group::class)]
final class GroupTest extends TestCase
{
    public function testAddingTheSameMemberTwiceYieldsOneMembership(): void
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
        );
        $member = $this->aMember(8000);

        $group->addMember($member);
        $group->addMember($member);

        self::assertCount(
            1,
            $group->getMemberships(),
        );
        self::assertTrue($group->isMember(8000));
    }

    public function testRemovingAMemberWhoIsNotInTheGroupIsANoOp(): void
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
        );
        $group->addMember($this->aMember(8000));

        $group->removeMember($this->aMember(8001));

        self::assertCount(
            1,
            $group->getMemberships(),
        );
        self::assertTrue($group->isMember(8000));
    }

    public function testARemovedMemberLeavesTheGroup(): void
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
        );
        $member = $this->aMember(8000);
        $group->addMember($member);

        $group->removeMember($member);

        self::assertCount(
            0,
            $group->getMemberships(),
        );
        self::assertFalse($group->isMember(8000));
    }

    public function testTheScimStateTravelsTogether(): void
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
        );

        self::assertNull($group->scimId);
        self::assertNull($group->scimSyncedAt);

        $group->scimId = 'remote-group';
        $group->setScimSyncedAt(
            new DateTimeImmutable('2025-01-02 03:04:05'),
        );

        self::assertSame(
            'remote-group',
            $group->scimId,
        );
        self::assertSame(
            '2025-01-02 03:04:05',
            $group->scimSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testADerivedGroupCarriesItsSourceKey(): void
    {
        $group = new Group(
            displayName: 'BOARD_Current',
        );
        $group->sourceKey = 'current';
        $group->boardMarker = 'current';

        self::assertTrue($group->derived);
        self::assertNull($group->status);

        $status = new Group(
            displayName: 'MEMBERS',
        );
        $status->sourceKey = 'members';
        $status->status = ScimGroupStatus::Members;

        self::assertSame(
            ScimGroupStatus::Members,
            $status->status,
        );
    }

    private function aMember(int $lidnr): Member
    {
        $member = new Member();
        $member->lidnr = $lidnr;

        return $member;
    }
}

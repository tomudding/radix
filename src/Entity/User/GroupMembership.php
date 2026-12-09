<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Decision\Member;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * One membership of a custom SCIM group: a group and one of the register's members. Graduates are
 * members of the projection like any other, so they need no separate kind.
 *
 * The membership goes with the group when the group is deleted, and with the member when the
 * projection drops a hard-deleted member's row.
 */
#[Entity]
#[UniqueConstraint(
    name: 'group_membership_uniq',
    columns: [
        'group_id',
        'member_lidnr',
    ],
)]
class GroupMembership
{
    use IdentifiableTrait;

    #[ManyToOne(
        targetEntity: Group::class,
        inversedBy: 'memberships',
    )]
    #[JoinColumn(
        name: 'group_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Group $group;

    #[ManyToOne(
        targetEntity: Member::class,
    )]
    #[JoinColumn(
        name: 'member_lidnr',
        referencedColumnName: 'lidnr',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Member $member;

    public function __construct(
        Group $group,
        Member $member,
    ) {
        $this->group = $group;
        $this->member = $member;
    }
}

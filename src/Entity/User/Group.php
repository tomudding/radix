<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Decision\Member;
use App\Entity\Decision\Organ;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Repository\User\GroupRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * A group the SCIM sync pushes to the source: one row per group, carrying the source's group
 * identifier and the last successful push, the state the old link table kept.
 *
 * A local-only group derives its membership from the register at push time: the source link says
 * which projection fact the membership comes from — a body's membership, one body function, one
 * association year's board, a fixed board drop, or a status — and nothing about its membership is
 * stored or editable. A custom group (GH-371) belongs to a body, stores its membership rows and
 * is managed by the body's keyholders.
 */
#[Entity(repositoryClass: GroupRepository::class)]
#[Table(name: '"Group"')]
#[UniqueConstraint(
    name: 'group_source_key_uniq',
    columns: [
        'sourceKey',
    ],
)]
class Group
{
    use IdentifiableTrait;

    /**
     * The name the group is pushed under, and what the source correlates groups by. A local-only
     * group keeps the name the resolver derived when it was last pushed; a custom group keeps
     * the name its keyholders set.
     */
    #[Column(type: Types::STRING)]
    public string $displayName;

    /**
     * Whether the membership is derived from the register (local-only) or stored on the group
     * (custom). The discriminator between the two kinds: local-only rows are read-only in the
     * administration, custom rows are editable by the body's keyholders.
     */
    #[Column(
        type: Types::BOOLEAN,
        options: ['default' => true],
    )]
    public bool $localOnly;

    /**
     * The body the group belongs to: a body's membership drop, a body function drop, or a custom
     * group. Null for the association-wide drops (boards and statuses).
     */
    #[ManyToOne(
        targetEntity: Organ::class,
    )]
    #[JoinColumn(
        name: 'organ_id',
        referencedColumnName: 'id',
        nullable: true,
    )]
    public ?Organ $organ = null;

    /**
     * Whether this row is a fraternity's inactive seat rather than the body's active membership.
     * Only meaningful with {@see $organ}; an inactive seat is its own row.
     */
    #[Column(
        type: Types::BOOLEAN,
        options: ['default' => false],
    )]
    public bool $inactiveSeat = false;

    /**
     * The officeholder function of a body function drop. Only meaningful with {@see $organ}.
     */
    #[Column(
        type: Types::STRING,
        enumType: InstallationFunctions::class,
        nullable: true,
    )]
    public ?InstallationFunctions $organFunction = null;

    /**
     * The first calendar year of the association year of a board drop (BOARD_44 is the board of
     * 2025-26, so its year is 2025). {@see \App\Entity\Decision\AssociationYear} is a value
     * object rather than an entity, so the year is carried as a number rather than a reference.
     */
    #[Column(
        type: Types::INTEGER,
        nullable: true,
    )]
    public ?int $boardYear = null;

    /**
     * The fixed board drop marker: `current`, `recent`, or a board function drop
     * (`function:<name>`, with a `:plus` suffix for the released-but-undischarged drop).
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $boardMarker = null;

    /**
     * The status drop: one membership type, or one of the fixed drops.
     */
    #[Column(
        type: Types::STRING,
        enumType: ScimGroupStatus::class,
        nullable: true,
    )]
    public ?ScimGroupStatus $status = null;

    /**
     * The identifier the SCIM source gave the group, null until the first successful push.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $scimId = null;

    /**
     * The last successful SCIM push of this group.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    public private(set) ?DateTimeImmutable $scimSyncedAt = null;

    /**
     * The stable identity the sync addresses the group by: a local-only group keeps the local id
     * its drops were keyed by (a foundation hash, a board key, a status key); a custom group
     * carries its own `GROUP:<id>` key once it has an id. Unique, and the lookup a sync message
     * resolves the row through.
     */
    #[Column(
        type: Types::STRING,
        length: 255,
        nullable: true,
    )]
    public ?string $sourceKey = null;

    /**
     * The stored membership of a custom group. A local-only group has none: its membership is
     * derived from the register at push time.
     *
     * @var Collection<array-key, GroupMembership>
     */
    #[OneToMany(
        targetEntity: GroupMembership::class,
        mappedBy: 'group',
        cascade: [
            'persist',
            'remove',
        ],
    )]
    private Collection $memberships;

    public function __construct(
        string $displayName,
        bool $localOnly = true,
        ?Organ $organ = null,
    ) {
        $this->displayName = $displayName;
        $this->localOnly = $localOnly;
        $this->organ = $organ;
        $this->memberships = new ArrayCollection();
    }

    /**
     * @return Collection<array-key, GroupMembership>
     */
    public function getMemberships(): Collection
    {
        return $this->memberships;
    }

    public function addMember(Member $member): void
    {
        if ($this->isMember($member->lidnr)) {
            return;
        }

        $this->memberships->add(new GroupMembership($this, $member));
    }

    public function removeMember(Member $member): void
    {
        foreach ($this->memberships as $membership) {
            if ($membership->member->lidnr !== $member->lidnr) {
                continue;
            }

            $this->memberships->removeElement($membership);

            return;
        }
    }

    public function isMember(int $lidnr): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->member->lidnr === $lidnr) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the timestamp of the last successful SCIM push. It is only sensible when a push just
     * succeeded, as on the mailing-list pattern this follows.
     */
    public function setScimSyncedAt(
        DateTimeImmutable $scimSyncedAt = new DateTimeImmutable(),
    ): void {
        $this->scimSyncedAt = $scimSyncedAt;
    }
}

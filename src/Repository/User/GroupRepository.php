<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\Decision\Organ;
use App\Entity\User\Group;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function array_map;
use function array_values;

/**
 * @extends ServiceEntityRepository<Group>
 */
class GroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Group::class,
        );
    }

    /**
     * The custom groups of a body, by display name. Derived groups are not looked up here:
     * their membership comes from the register, and the administration lists them through the resolver.
     *
     * @return list<Group>
     */
    public function findCustomByOrgan(Organ $organ): array
    {
        return $this->createQueryBuilder('g')
            ->where('g.derived = false')
            ->andWhere('g.organ = :organ')
            ->setParameter(
                'organ',
                $organ,
            )
            ->orderBy(
                'g.displayName',
                'ASC',
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * The membership numbers of a custom group's stored members, without loading the members
     * themselves: the sync resolves them to SCIM ids in one more query.
     *
     * @return list<int>
     */
    public function findMemberLidnrs(Group $group): array
    {
        return array_values(array_map(
            static fn (array $row): int => (int) $row['lidnr'],
            $this->createQueryBuilder('g')
                ->select('IDENTITY(mg.member) AS lidnr')
                ->innerJoin(
                    'g.memberships',
                    'mg',
                )
                ->where('g = :group')
                ->setParameter(
                    'group',
                    $group,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The source keys of the custom groups the member's stored memberships are in, so a user sync
     * can resync every group whose membership the member's SCIM id just made resolvable.
     *
     * @return list<string>
     */
    public function findCustomSourceKeysForMember(int $lidnr): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['sourceKey'],
            $this->createQueryBuilder('g')
                ->select('g.sourceKey AS sourceKey')
                ->innerJoin(
                    'g.memberships',
                    'm',
                )
                ->where('g.derived = false')
                ->andWhere('m.member = :lidnr')
                ->andWhere('g.sourceKey IS NOT NULL')
                ->setParameter(
                    'lidnr',
                    $lidnr,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The source keys of every custom group, for the full sweep the administration asks for.
     *
     * @return list<string>
     */
    public function findCustomSourceKeys(): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['sourceKey'],
            $this->createQueryBuilder('g')
                ->select('g.sourceKey AS sourceKey')
                ->where('g.derived = false')
                ->andWhere('g.sourceKey IS NOT NULL')
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The groups the source has, so the administration's sync page can count them.
     */
    public function countWithScimId(): int
    {
        return (int) $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('g.scimId IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The groups the source has whose push never completed: a SCIM id without a sync
     * timestamp.
     */
    public function countPushedWithoutSync(): int
    {
        return (int) $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('g.scimId IS NOT NULL')
            ->andWhere('g.scimSyncedAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The timestamp of the newest successful group push, or null when no group ever synced.
     */
    public function maxScimSyncedAt(): ?DateTimeImmutable
    {
        $row = $this->createQueryBuilder('g')
            ->select('MAX(g.scimSyncedAt) AS lastSyncedAt')
            ->getQuery()
            ->getSingleResult();

        // An aggregate loses the column's type mapping and comes back as a string.
        if (null === $row['lastSyncedAt']) {
            return null;
        }

        return new DateTimeImmutable($row['lastSyncedAt']);
    }
}

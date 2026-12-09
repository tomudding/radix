<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Entity\Decision\Member;
use App\Entity\User\Group;
use App\Repository\Decision\MemberRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_map;
use function count;

/**
 * What the administration's sync page reads: the counts of the objects the source manages, the
 * newest push, the pushes that never completed, and the association-wide groups listed
 * read-only. The state is written by the sync handlers, so the seed has none; each test builds
 * the state it reports.
 */
#[CoversClass(ScimSyncStatusProvider::class)]
final class ScimSyncStatusProviderTest extends DatabaseTestCase
{
    private ScimSyncStatusProvider $provider;
    private ScimGroupResolver $groupResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = self::getContainer()->get(ScimSyncStatusProvider::class);
        $this->groupResolver = self::getContainer()->get(ScimGroupResolver::class);
    }

    public function testAnEmptyStateReportsNothingSynced(): void
    {
        $status = $this->provider->status();

        self::assertTrue($status->enabled);
        // The base URL is the environment's configuration, not behaviour; only that it is passed
        // through matters here.
        self::assertNotSame(
            '',
            $status->baseUrl,
        );
        self::assertSame(
            0,
            $status->memberCount,
        );
        self::assertSame(
            0,
            $status->groupCount,
        );
        self::assertSame(
            0,
            $status->neverSynced,
        );
        self::assertNull($status->lastSyncedAt);

        // Every association-wide group is still listed, without a SCIM state until it is pushed.
        self::assertCount(
            count($this->groupResolver->associationWideSourceKeys()),
            $status->associationWide,
        );
        self::assertContains(
            'BOARD_Current',
            array_map(
                static fn (object $group): string => $group->displayName,
                $status->associationWide,
            ),
        );
    }

    public function testItCountsTheObjectsAndReportsTheNewestPush(): void
    {
        $members = self::getContainer()->get(MemberRepository::class)->findAll();
        $member = $members[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        $member->scimId = 'remote-user';
        $member->setScimSyncedAt(
            new DateTimeImmutable('2025-01-02 00:00:00'),
        );

        $this->aGroup(
            scimId: 'remote-group',
            syncedAt: new DateTimeImmutable('2025-01-03 00:00:00'),
        );

        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            1,
            $status->memberCount,
        );
        self::assertSame(
            1,
            $status->groupCount,
        );
        self::assertSame(
            0,
            $status->neverSynced,
        );
        self::assertSame(
            '2025-01-03 00:00:00',
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testItReportsTheObjectsWhosePushNeverCompleted(): void
    {
        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        // A SCIM id without a sync timestamp: the sync sets both together on a successful
        // push, so the test writes the id alone to build this state.
        $member->scimId = 'remote-user';

        $this->aGroup(
            scimId: 'remote-group',
            syncedAt: null,
        );

        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            2,
            $status->neverSynced,
        );
        self::assertNull($status->lastSyncedAt);
    }

    public function testItListsTheAssociationWideGroupsWithTheirState(): void
    {
        $this->aGroup(
            sourceKey: ScimGroupResolver::BOARD_CURRENT,
            displayName: 'BOARD_Current',
            boardMarker: ScimGroupResolver::BOARD_CURRENT,
            scimId: 'remote-board',
            syncedAt: new DateTimeImmutable('2025-01-02 00:00:00'),
        );
        $this->entityManager->flush();

        $status = $this->provider->status();

        $current = null;
        foreach ($status->associationWide as $group) {
            if ('BOARD_Current' === $group->displayName) {
                $current = $group;

                break;
            }
        }

        self::assertNotNull($current);
        self::assertSame(
            'remote-board',
            $current->scimId,
        );
        self::assertSame(
            '2025-01-02 00:00:00',
            $current->scimSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    private function aGroup(
        ?string $sourceKey = null,
        string $displayName = 'Study group',
        ?string $boardMarker = null,
        ?string $scimId = null,
        ?DateTimeImmutable $syncedAt = null,
    ): Group {
        $group = new Group(
            displayName: $displayName,
        );
        if (null !== $sourceKey) {
            $group->sourceKey = $sourceKey;
        }

        if (null !== $boardMarker) {
            $group->boardMarker = $boardMarker;
        }

        $group->scimId = $scimId;
        if (null !== $syncedAt) {
            $group->setScimSyncedAt($syncedAt);
        }

        $this->entityManager->persist($group);

        return $group;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Scim;

use App\Entity\User\Group;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\MessageHandler\Scim\SyncGroupHandler;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganMemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_diff;
use function array_map;
use function array_slice;
use function array_values;

/**
 * @covers \App\MessageHandler\Scim\SyncGroupHandler
 */
final class SyncGroupHandlerTest extends DatabaseTestCase
{
    private const int ORGAN = 5;

    private FakeScimClient $client;
    private MessageBusInterface $bus;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeScimClient();
        $this->dispatched = [];
        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });

        if ([] !== $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN)) {
            return;
        }

        self::markTestSkipped('The seed body must have current members.');
    }

    public function testItCreatesTheActiveBodyGroupWithTheCurrentMembers(): void
    {
        $this->seedScimIds(
            $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN),
        );

        $this->handler()->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        self::assertCount(
            1,
            $this->client->createdGroups,
        );
        $group = $this->client->createdGroups[0];
        $organ = self::getContainer()->get(OrganRepository::class)->findOrgan(self::ORGAN);
        self::assertNotNull($organ);
        self::assertSame(
            'BODY_' . $organ->abbr,
            $group->displayName,
        );
        // The external identifier is the foundation hash, not the abbreviation, so a later body
        // reusing the letters stays distinct.
        self::assertSame(
            'BODY:' . $organ->foundation->getHash(),
            $group->externalId,
        );
        self::assertEqualsCanonicalizing(
            array_map(
                static fn (int $lidnr): string => 'user-remote-' . $lidnr,
                $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN),
            ),
            $group->memberRemoteIds,
        );

        $row = $this->row();
        self::assertNotNull($row);
        self::assertTrue($row->localOnly);
        self::assertSame(
            $this->bodyHash(),
            $row->sourceKey,
        );
        self::assertSame(
            'group-remote-1',
            $row->scimId,
        );
        self::assertNotNull($row->scimSyncedAt);
    }

    public function testItDispatchesUserSyncsAndDefersWhenAMemberHasNoScimId(): void
    {
        $lidnrs = $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN);
        $this->seedScimIds([array_values($lidnrs)[0]]);

        $this->handler()->__invoke($this->bodyMessage());

        self::assertSame(
            [],
            $this->client->calls,
        );

        $expected = array_map(
            static fn (int $lidnr): SyncUserMessage => new SyncUserMessage($lidnr),
            array_values(array_diff($lidnrs, [array_values($lidnrs)[0]])),
        );
        self::assertEquals(
            $expected,
            $this->dispatched,
        );

        // The row is created on the first push even when the membership defers: it carries the
        // sync state the group will need once the members have their ids.
        $row = $this->row();
        self::assertNotNull($row);
        self::assertNull($row->scimId);
        self::assertNull($row->scimSyncedAt);
    }

    public function testItPushesTheFullStateOnEveryDispatch(): void
    {
        $this->seedScimIds(
            $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN),
        );

        $handler = $this->handler();
        $handler->__invoke($this->bodyMessage());
        $this->client->calls = [];

        // Nothing is skipped: the push is idempotent and the source may have changed what it
        // holds, so the second dispatch updates the full state again.
        $handler->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'updateGroup',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'group-remote-1',
            $this->row()?->scimId,
        );
    }

    public function testItRecreatesWhenTheRemoteGroupVanished(): void
    {
        $this->seedScimIds(
            $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN),
        );

        $handler = $this->handler();
        $handler->__invoke($this->bodyMessage());

        $this->client->updateGroupFailure = new ScimNotFoundException('PUT /Groups/group-remote-1');
        $this->client->calls = [];

        $handler->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'updateGroup',
                'createGroup',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'group-remote-1',
            $this->row()?->scimId,
        );
    }

    public function testItPushesTheCustomGroupWithItsStoredMembership(): void
    {
        $lidnrs = array_slice(
            $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN),
            0,
            2,
        );
        $this->seedScimIds($lidnrs);
        $group = $this->aCustomGroup($lidnrs);

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $group->sourceKey,
        ));

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        $pushed = $this->client->createdGroups[0];
        self::assertSame(
            'Study group',
            $pushed->displayName,
        );
        self::assertSame(
            'GROUP:' . $group->id,
            $pushed->externalId,
        );
        self::assertEqualsCanonicalizing(
            array_map(
                static fn (int $lidnr): string => 'user-remote-' . $lidnr,
                $lidnrs,
            ),
            $pushed->memberRemoteIds,
        );

        self::assertSame(
            'group-remote-1',
            $this->groupRepository()->find($group->id)?->scimId,
        );
    }

    public function testItDefersTheCustomGroupWhenAMemberHasNoScimId(): void
    {
        $lidnrs = $this->organMemberRepository()->findCurrentMemberLidnrs(self::ORGAN);
        $group = $this->aCustomGroup(
            array_slice(
                $lidnrs,
                0,
                2,
            ),
        );

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $group->sourceKey,
        ));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertEquals(
            array_map(
                static fn (int $lidnr): SyncUserMessage => new SyncUserMessage($lidnr),
                array_slice(
                    $lidnrs,
                    0,
                    2,
                ),
            ),
            $this->dispatched,
        );
    }

    public function testItSkipsAKeyThatNamesNoGroup(): void
    {
        $handler = $this->handler();

        // A foundation hash the projection does not hold, and a custom group whose row is gone.
        $handler->__invoke(new SyncGroupMessage('BV-99999.99999.99999.99999'));
        $handler->__invoke(new SyncGroupMessage('GROUP:99999'));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertSame(
            0,
            $this->groupRepository()->count([]),
        );
    }

    public function testItDoesNothingWhenDisabled(): void
    {
        $this->handler(scimEnabled: false)->__invoke($this->bodyMessage());

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertNull($this->row());
    }

    private function handler(bool $scimEnabled = true): SyncGroupHandler
    {
        $container = self::getContainer();

        return new SyncGroupHandler(
            $this->client,
            $container->get(GroupScimMapper::class),
            $container->get(ScimGroupResolver::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $this->entityManager,
            $this->bus,
            self::createStub(LoggerInterface::class),
            $scimEnabled,
        );
    }

    /**
     * @param list<int> $lidnrs
     */
    private function seedScimIds(array $lidnrs): void
    {
        foreach ($lidnrs as $lidnr) {
            $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
            self::assertNotNull($member);
            $member->scimId = 'user-remote-' . $lidnr;
        }

        $this->entityManager->flush();
    }

    /**
     * @param list<int> $lidnrs
     */
    private function aCustomGroup(array $lidnrs): Group
    {
        $organ = self::getContainer()->get(OrganRepository::class)->findOrgan(self::ORGAN);
        self::assertNotNull($organ);

        $group = new Group(
            displayName: 'Study group',
            localOnly: false,
            organ: $organ,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        foreach ($lidnrs as $lidnr) {
            $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
            self::assertNotNull($member);
            $group->addMember($member);
        }

        $this->entityManager->flush();

        return $group;
    }

    private function bodyHash(): string
    {
        $organ = self::getContainer()->get(OrganRepository::class)->findOrgan(self::ORGAN);
        self::assertNotNull($organ);

        return $organ->foundation->getHash();
    }

    private function bodyMessage(): SyncGroupMessage
    {
        return new SyncGroupMessage(
            $this->bodyHash(),
        );
    }

    private function organMemberRepository(): OrganMemberRepository
    {
        return self::getContainer()->get(OrganMemberRepository::class);
    }

    private function groupRepository(): GroupRepository
    {
        return self::getContainer()->get(GroupRepository::class);
    }

    private function row(): ?Group
    {
        return $this->groupRepository()->findOneBy(
            [
                'sourceKey' => $this->bodyHash(),
            ],
        );
    }
}

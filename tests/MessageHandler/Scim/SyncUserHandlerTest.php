<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Scim;

use App\Entity\Database\Enums\MembershipTypes;
use App\Entity\Database\Enums\Studies;
use App\Entity\Decision\Member;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\MessageHandler\Scim\SyncUserHandler;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\UserScimMapper;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_map;

/**
 * @covers \App\MessageHandler\Scim\SyncUserHandler
 */
final class SyncUserHandlerTest extends DatabaseTestCase
{
    private const int MEMBER = 8000;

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
    }

    public function testItCreatesTheRemoteUserAndStoresTheScimId(): void
    {
        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'createUser',
            ],
            $this->client->calls,
        );
        self::assertCount(
            1,
            $this->client->createdUsers,
        );
        $sent = $this->client->createdUsers[0];
        self::assertSame(
            'm8000',
            $sent->userName,
        );
        self::assertSame(
            '8000',
            $sent->externalId,
        );
        self::assertTrue($sent->active);

        $member = $this->member();
        self::assertSame(
            'user-remote-1',
            $member->scimId,
        );
        self::assertNotNull($member->scimSyncedAt);
    }

    public function testItUpdatesWhenTheMemberCarriesAnId(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'updateUser',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'user-remote-old',
            $this->member()->scimId,
        );
        self::assertNotNull($this->member()->scimSyncedAt);
    }

    public function testItPushesAgainOnEveryDispatchWithoutComparingPayloads(): void
    {
        $handler = $this->handler();
        $handler->__invoke(new SyncUserMessage(self::MEMBER));
        $this->client->calls = [];

        // The first push stored the id, so the second one updates: nothing is skipped, because
        // the push is idempotent and the source may have changed what it holds.
        $handler->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'updateUser',
            ],
            $this->client->calls,
        );
    }

    public function testItRecreatesWhenTheRemoteObjectVanished(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();
        $this->client->updateUserFailure = new ScimNotFoundException('PUT /Users/user-remote-old');

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'updateUser',
                'createUser',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'user-remote-1',
            $this->member()->scimId,
        );
    }

    public function testItRethrowsAndKeepsTheIdOnAFailure(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();
        $this->client->updateUserFailure = new ScimException(
            'PUT /Users/user-remote-old',
            401,
            false,
            'Invalid token',
        );

        $caught = null;
        try {
            $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));
        } catch (ScimException $exception) {
            $caught = $exception;
        }

        self::assertNotNull($caught);
        self::assertSame(
            'user-remote-old',
            $this->member()->scimId,
        );
        self::assertNull($this->member()->scimSyncedAt);
    }

    public function testItDispatchesAGroupSyncForEachGroupOfTheMember(): void
    {
        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        $expected = array_map(
            static fn (string $key): SyncGroupMessage => new SyncGroupMessage($key),
            self::getContainer()->get(ScimGroupResolver::class)->refsForMember(self::MEMBER),
        );
        self::assertEquals(
            $expected,
            $this->dispatched,
        );
    }

    public function testItResyncsTheCustomGroupsTheMemberSitsIn(): void
    {
        $group = $this->aCustomGroupWithMember(self::MEMBER);

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        $expected = array_map(
            static fn (string $key): SyncGroupMessage => new SyncGroupMessage($key),
            [
                ...self::getContainer()->get(ScimGroupResolver::class)->refsForMember(self::MEMBER),
                (string) $group->sourceKey,
            ],
        );
        self::assertEqualsCanonicalizing(
            $expected,
            $this->dispatched,
        );
    }

    public function testItDoesNotResyncGroupsWhenThePushLeftTheIdAsItWas(): void
    {
        // The repair loop only owes a group resync when the push established or changed the
        // member's SCIM id; an unchanged push re-syncs nothing, so the nightly sweep pushes
        // every group once instead of once per member.
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'updateUser',
            ],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testItDoesNothingWhenDisabled(): void
    {
        $this->handler(scimEnabled: false)->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertNull($this->member()->scimId);
    }

    public function testItSyncsAMemberWithoutAWebsiteAccount(): void
    {
        $this->createMemberWithoutAccount(999_999);

        $this->handler()->__invoke(new SyncUserMessage(999_999));

        self::assertSame(
            [
                'createUser',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'm999999',
            $this->client->createdUsers[0]->userName,
        );
    }

    public function testItMarksALapsedMemberInactive(): void
    {
        $member = $this->createMemberWithoutAccount(999_997);
        $member->expiration = new DateTimeImmutable('-1 day');
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(999_997));

        self::assertSame(
            [
                'createUser',
            ],
            $this->client->calls,
        );
        self::assertFalse($this->client->createdUsers[0]->active);
    }

    public function testItMarksALapsedGraduateInactive(): void
    {
        $member = $this->createMemberWithoutAccount(999_996);
        $member->type = MembershipTypes::Graduate;
        $member->expiration = new DateTimeImmutable('-1 day');
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(999_996));

        self::assertSame(
            [
                'createUser',
            ],
            $this->client->calls,
        );
        self::assertFalse($this->client->createdUsers[0]->active);
    }

    public function testItDoesNothingForAMemberTheRegisterNoLongerHolds(): void
    {
        // The deactivation of a gone member is the reconciliation's job, from the source's own
        // listing: a hard-deleted member leaves no projection row to store anything on.
        $this->handler()->__invoke(new SyncUserMessage(999_998));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    private function handler(bool $scimEnabled = true): SyncUserHandler
    {
        $container = self::getContainer();

        return new SyncUserHandler(
            $this->client,
            $container->get(UserScimMapper::class),
            $container->get(MemberRepository::class),
            $container->get(GroupRepository::class),
            $container->get(ScimGroupResolver::class),
            $this->entityManager,
            $this->bus,
            self::createStub(LoggerInterface::class),
            $scimEnabled,
        );
    }

    private function member(): Member
    {
        $member = self::getContainer()->get(MemberRepository::class)->find(self::MEMBER);
        self::assertNotNull($member);

        return $member;
    }

    private function aCustomGroupWithMember(int $lidnr): Group
    {
        $organ = self::getContainer()->get(OrganRepository::class)->findAll()[0];
        $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
        self::assertNotNull($member);

        $group = new Group(
            displayName: 'Study group',
            localOnly: false,
            organ: $organ,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $group->addMember($member);
        $this->entityManager->flush();

        return $group;
    }

    private function createMemberWithoutAccount(int $lidnr): Member
    {
        $member = new Member();
        $member->lidnr = $lidnr;
        $member->firstName = 'No';
        $member->middleName = '';
        $member->initials = 'N';
        $member->lastName = 'Account';
        $member->generation = 2024;
        $member->type = MembershipTypes::Ordinary;
        $member->study = Studies::Unknown;
        $member->changedOn = new DateTimeImmutable();
        $member->expiration = new DateTimeImmutable('+1 year');
        $member->birth = new DateTimeImmutable('2000-01-01');
        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $member;
    }
}

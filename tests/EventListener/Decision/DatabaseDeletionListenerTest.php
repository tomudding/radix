<?php

declare(strict_types=1);

namespace App\Tests\EventListener\Decision;

use App\Entity\Database\Address;
use App\Entity\Database\Decision;
use App\Entity\Database\MailingList;
use App\Entity\Database\MailingListMember;
use App\Entity\Database\Meeting;
use App\Entity\Database\Member;
use App\EventListener\Decision\DatabaseDeletionListener;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\BoardMemberRepository;
use App\Repository\Decision\KeyholderRepository;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganMemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Decision\MeetingService;
use App\Service\Decision\MemberService;
use App\Service\Decision\MiscService;
use App\Service\Decision\ProjectionState;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A ledger record is removed from the projection before deletion, while its relations are still readable.
 */
#[AllowMockObjectsWithoutExpectations]
final class DatabaseDeletionListenerTest extends TestCase
{
    private ProjectionState $state;

    private MeetingService&MockObject $meetingService;

    private MemberService&MockObject $memberService;

    private MiscService&MockObject $miscService;

    private EntityManagerInterface&MockObject $emWeb;

    private MessageBusInterface&MockObject $messageBus;

    private ScimSyncDispatcher $scimSync;

    private bool $expectsFlush = true;

    protected function setUp(): void
    {
        $this->state = new ProjectionState();
        $this->meetingService = $this->createMock(MeetingService::class);
        $this->memberService = $this->createMock(MemberService::class);
        $this->miscService = $this->createMock(MiscService::class);
        $this->emWeb = $this->createMock(EntityManagerInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->scimSync = new ScimSyncDispatcher(
            $this->messageBus,
            $this->createMock(MemberRepository::class),
            $this->createMock(GroupRepository::class),
            new ScimGroupResolver(
                $this->createMock(OrganRepository::class),
                $this->createMock(OrganMemberRepository::class),
                $this->createMock(BoardMemberRepository::class),
                $this->createMock(MemberRepository::class),
                $this->createMock(KeyholderRepository::class),
            ),
            true,
        );
    }

    public function testAnAddressIsRemovedFromTheProjection(): void
    {
        $this->memberService->expects(self::once())->method('deleteAddress');

        $this->remove($this->entity(Address::class));
    }

    public function testAMemberIsRemovedFromTheProjection(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('deleteMember');

        $groupKeys = [];
        $userLidnrs = [];
        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$groupKeys, &$userLidnrs): Envelope {
                if ($message instanceof SyncGroupMessage) {
                    $groupKeys[] = $message->getSourceKey();
                }

                if ($message instanceof SyncUserMessage) {
                    $userLidnrs[] = $message->getLidnr();
                }

                return new Envelope($message);
            });

        $this->remove($member);

        // The account of a member the register no longer holds is the reconciliation's job, from
        // the source's own listing: no user sync is dispatched. The groups the member was in are
        // synced so the member is removed from them at once.
        self::assertSame(
            [],
            $userLidnrs,
        );
        self::assertContains(
            'current',
            $groupKeys,
        );
        self::assertContains(
            'recent',
            $groupKeys,
        );
    }

    /**
     * Nothing removes a meeting, and the effect on its projected decisions is undefined, so the removal is refused.
     */
    public function testRemovingAMeetingIsRefused(): void
    {
        $this->expectsFlush = false;
        $this->expectException(RuntimeException::class);

        $this->remove($this->entity(Meeting::class));
    }

    public function testADecisionIsRemovedFromTheProjection(): void
    {
        $this->meetingService->expects(self::once())->method('deleteDecision');

        $this->remove($this->entity(Decision::class));
    }

    public function testAMailingListIsRemovedFromTheProjection(): void
    {
        $this->miscService->expects(self::once())->method('deleteList');

        $this->remove($this->entity(MailingList::class));
    }

    public function testASubscriptionIsRemovedFromTheProjection(): void
    {
        $this->miscService->expects(self::once())->method('deleteListMembership');

        $this->remove($this->entity(MailingListMember::class));
    }

    public function testAnEntityTheProjectionDoesNotKnowIsIgnored(): void
    {
        $this->expectsFlush = false;

        $this->remove(new stdClass());
    }

    public function testNothingIsRemovedWhileTheProjectionIsDisabled(): void
    {
        $this->expectsFlush = false;
        $this->state->disable();

        $this->memberService->expects(self::never())->method('deleteMember');
        $this->messageBus->expects(self::never())->method('dispatch');

        $this->remove($this->entity(Member::class));
    }

    private function remove(object $entity): void
    {
        $this->listener()->preRemove(new PreRemoveEventArgs($entity, $this->emWeb));
    }

    private function listener(): DatabaseDeletionListener
    {
        $this->emWeb->expects($this->expectsFlush ? self::once() : self::never())->method('flush');

        return new DatabaseDeletionListener(
            $this->state,
            $this->meetingService,
            $this->memberService,
            $this->miscService,
            $this->emWeb,
            $this->scimSync,
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function entity(string $class): object
    {
        return self::createStub($class);
    }
}

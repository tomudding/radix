<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Database\SubDecision;
use App\Entity\Database\SubDecision\Board\Installation as LedgerBoardInstallation;
use App\Entity\Database\SubDecision\Installation as LedgerOrganInstallation;
use App\Entity\Database\SubDecision\Key\Granting as LedgerKeyGranting;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function sprintf;

/**
 * The register writes the dispatcher reacts to: a key grant or withdrawal dispatches the fixed
 * keyholders group, a board installation the current and recent groups plus the group of the
 * board function it fills, and every message carries the group's source key.
 */
#[CoversClass(ScimSyncDispatcher::class)]
final class ScimSyncDispatcherTest extends DatabaseTestCase
{
    public function testAKeyGrantingDispatchesTheKeyholdersGroup(): void
    {
        $granting = self::ledger()->getRepository(LedgerKeyGranting::class)->findOneBy([]);
        self::assertNotNull($granting);

        $dispatched = $this->dispatchFor($granting);

        self::assertCount(
            1,
            $dispatched,
        );
        self::assertInstanceOf(
            SyncGroupMessage::class,
            $dispatched[0],
        );
        self::assertSame(
            ScimGroupResolver::STATUS_KEYHOLDERS,
            $dispatched[0]->getSourceKey(),
        );
    }

    public function testABoardInstallationDispatchesTheBoardDropsAndItsFunction(): void
    {
        $installation = self::ledger()->getRepository(LedgerBoardInstallation::class)->findOneBy([]);
        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $boardKeys = [
            ScimGroupResolver::BOARD_CURRENT,
            ScimGroupResolver::BOARD_RECENT,
            ScimGroupResolver::boardFunctionKey($installation->function),
        ];
        $boardMessages = array_filter(
            $dispatched,
            static fn (object $message): bool => $message instanceof SyncGroupMessage,
        );
        self::assertCount(
            count($boardKeys),
            $boardMessages,
        );
        self::assertSame(
            $boardKeys,
            array_map(
                static fn (SyncGroupMessage $message): string => $message->getSourceKey(),
                array_values($boardMessages),
            ),
        );
    }

    public function testAnOrganInstallationDispatchesItsBodyAndFunctionGroups(): void
    {
        $installation = null;
        foreach (self::ledger()->getRepository(LedgerOrganInstallation::class)->findAll() as $candidate) {
            if (InstallationFunctions::Chair === $candidate->function) {
                $installation = $candidate;

                break;
            }
        }

        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $functionKey = ScimGroupResolver::bodyFunctionKey(
            $this->foundationKey($installation),
            InstallationFunctions::Chair,
        );
        self::assertSame(
            [
                $this->foundationKey($installation),
                $functionKey,
            ],
            array_map(
                static fn (object $message): string => $message instanceof SyncGroupMessage
                    ? $message->getSourceKey()
                    : '',
                $dispatched,
            ),
        );
    }

    public function testAnOrganInstallationOfTheMemberFunctionDispatchesOnlyTheBodyGroup(): void
    {
        $installation = null;
        foreach (self::ledger()->getRepository(LedgerOrganInstallation::class)->findAll() as $candidate) {
            if (InstallationFunctions::Member === $candidate->function) {
                $installation = $candidate;

                break;
            }
        }

        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $groupMessages = array_values(array_filter(
            $dispatched,
            static fn (object $message): bool => $message instanceof SyncGroupMessage,
        ));
        self::assertCount(
            1,
            $groupMessages,
        );
        self::assertSame(
            $this->foundationKey($installation),
            $groupMessages[0]->getSourceKey(),
        );
    }

    /**
     * The ledger manager: the subdecisions the dispatcher reacts to live on it.
     */
    private static function ledger(): EntityManagerInterface
    {
        $database = self::getContainer()->get('doctrine')->getManager('database');
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $database,
        );

        return $database;
    }

    /**
     * @return list<object>
     */
    private function dispatchFor(SubDecision $subDecision): array
    {
        $dispatched = [];
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')
            ->willReturnCallback(static function (object $message, array $context = []) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });

        $container = self::getContainer();
        $dispatcher = new ScimSyncDispatcher(
            $bus,
            $container->get(MemberRepository::class),
            $container->get(GroupRepository::class),
            $container->get(ScimGroupResolver::class),
            true,
        );
        $dispatcher->subDecisionChanged($subDecision);

        return $dispatched;
    }

    /**
     * The projection's form of the installation's foundation key: the same composite the
     * dispatcher renders, which is the body group's source key.
     */
    private function foundationKey(LedgerOrganInstallation $installation): string
    {
        return sprintf(
            '%s-%d.%d.%d.%d',
            $installation->foundation->getMeetingType()->value,
            $installation->foundation->getMeetingNumber(),
            $installation->foundation->getDecisionPoint(),
            $installation->foundation->getDecisionNumber(),
            $installation->foundation->sequence,
        );
    }
}

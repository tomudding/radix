<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command\Scim;

use App\Command\Scim\ReconcileCommand;
use App\Entity\Decision\Member;
use App\Entity\Decision\Organ;
use App\Entity\User\Group;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimOperation;
use App\Service\Scim\ScimUser;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\MessageHandler\Scim\FakeScimClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function count;

/**
 * `app:scim:reconcile` pushes every user and group unconditionally, deactivates the accounts of
 * members the register no longer holds from the source's own listing, and reports the orphans it
 * never deletes.
 *
 * The source is the fake client, so every remote state in these tests is exactly the one the test
 * puts in its lists; the bus is a stub that records what the command dispatched.
 */
#[CoversClass(ReconcileCommand::class)]
final class ReconcileCommandTest extends DatabaseTestCase
{
    private FakeScimClient $client;
    private LoggerInterface $logger;
    private MessageBusInterface $bus;
    private ReconcileCommand $command;
    private ScimGroupResolver $groupResolver;

    /** @var list<object> */
    private array $dispatched = [];

    private string $display = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeScimClient();
        $this->logger = self::createStub(LoggerInterface::class);
        $this->dispatched = [];
        $this->display = '';
        $this->groupResolver = self::getContainer()->get(ScimGroupResolver::class);

        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });

        $this->command = $this->makeCommand();
    }

    public function testItDispatchesEveryMemberAndGroup(): void
    {
        $this->invoke();

        $expected = [];
        foreach ($this->localMembers() as $member) {
            $expected[] = [
                'user',
                (int) $member->lidnr,
            ];
        }

        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            $expected[] = [
                'group',
                $sourceKey,
            ];
        }

        self::assertSame(
            $expected,
            $this->sequence(),
        );
        self::assertStringContainsString(
            'Dispatched ' . count($this->localMembers()) . ' users',
            $this->display,
        );
    }

    public function testItDispatchesTheCustomGroupsToo(): void
    {
        $group = $this->aCustomGroup();

        $this->invoke();

        $dispatchedGroupKeys = [];
        foreach ($this->dispatched as $message) {
            if (!($message instanceof SyncGroupMessage)) {
                continue;
            }

            $dispatchedGroupKeys[] = $message->getSourceKey();
        }

        self::assertContains(
            (string) $group->sourceKey,
            $dispatchedGroupKeys,
        );
    }

    public function testItDeactivatesTheAccountsOfGoneMembers(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
            // A member the register holds: the push covers it, the deactivation does not.
            new ScimUser(
                userName: 'm8000',
                remoteId: 'held-1',
                active: true,
            ),
        ];

        $this->invoke();

        self::assertEquals(
            [
                [
                    'gone-1',
                    [
                        ScimOperation::replace(
                            'active',
                            false,
                        ),
                    ],
                ],
            ],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            'Deactivated 1 account',
            $this->display,
        );
    }

    public function testItReportsTheParkedAccountsOfGoneMembersAsOrphans(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99998',
                remoteId: 'parked-1',
                active: false,
            ),
            // Not the sync's scheme: the source's own account, never touched.
            new ScimUser(
                userName: 'akadmin',
                remoteId: 'native-1',
            ),
        ];

        $this->invoke();

        self::assertSame(
            [],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            '1: m99998',
            $this->display,
        );
        self::assertStringNotContainsString(
            'akadmin',
            $this->display,
        );
    }

    public function testItReportsTheGroupsNoLocalGroupProduces(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Leftover body',
                externalId: 'BODY:BV-99999.99999.99999.99999',
                remoteId: 'group-remote-leftover',
            ),
            // The sync produces this drop, so the dispatched group sync adopts it.
            new ScimGroup(
                displayName: 'BOARD_Current',
                externalId: 'board:current',
                remoteId: 'group-remote-current',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'BODY:BV-99999.99999.99999.99999',
            $this->display,
        );
        self::assertStringNotContainsString(
            'board:current',
            $this->display,
        );
    }

    public function testItReportsTheCustomGroupWhoseRowIsGone(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Deleted custom group',
                externalId: 'GROUP:99999',
                remoteId: 'group-remote-gone',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'GROUP:99999',
            $this->display,
        );
    }

    public function testADryRunDispatchesAndPatchesNothing(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
        ];

        $this->invoke([
            '--dry-run' => true,
        ]);

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertSame(
            [],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            'would dispatch',
            $this->display,
        );
        self::assertStringContainsString(
            'would deactivate',
            $this->display,
        );
    }

    public function testTheTypeOptionLimitsTheRun(): void
    {
        $this->invoke([
            '--type' => [
                'user',
            ],
        ]);

        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncUserMessage::class,
                $message,
            );
        }

        $this->dispatched = [];
        $this->invoke([
            '--type' => [
                'group',
            ],
        ]);

        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncGroupMessage::class,
                $message,
            );
        }
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute([
            '--type' => [
                'user',
                'banana',
            ],
        ]);

        self::assertSame(
            Command::INVALID,
            $tester->getStatusCode(),
        );
        self::assertStringContainsString(
            '--type may only be "user" and "group"',
            $tester->getDisplay(),
        );
    }

    public function testADisabledScimRefusesToRun(): void
    {
        $this->command = $this->makeCommand(
            scimEnabled: false,
        );

        $this->invoke();

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertStringContainsString(
            'SCIM is disabled',
            $this->display,
        );
        self::assertSame(
            [],
            $this->client->calls,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function invoke(array $input = []): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute($input);
        $this->display = $tester->getDisplay();
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $this->display,
        );
    }

    private function makeCommand(
        bool $scimEnabled = true,
    ): ReconcileCommand {
        $container = self::getContainer();
        $command = new ReconcileCommand(
            $this->client,
            $container->get(MemberRepository::class),
            $container->get(GroupRepository::class),
            $this->groupResolver,
            $this->bus,
            $this->logger,
            $scimEnabled,
        );
        $command->setRunLockFactory(
            $container->get('lock.factory'),
        );

        return $command;
    }

    /**
     * The dispatched messages as kind and identifier pairs, in order.
     *
     * @return list<array{0: string, 1: int|string}>
     */
    private function sequence(): array
    {
        $sequence = [];
        foreach ($this->dispatched as $message) {
            if ($message instanceof SyncUserMessage) {
                $sequence[] = [
                    'user',
                    $message->getLidnr(),
                ];
            } elseif ($message instanceof SyncGroupMessage) {
                $sequence[] = [
                    'group',
                    $message->getSourceKey(),
                ];
            }
        }

        return $sequence;
    }

    private function aCustomGroup(): Group
    {
        $organ = self::getContainer()->get(OrganRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Organ::class,
            $organ,
        );

        $group = new Group(
            displayName: 'Study group',
            localOnly: false,
            organ: $organ,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $this->entityManager->flush();

        return $group;
    }

    /**
     * @return list<Member>
     */
    private function localMembers(): array
    {
        return self::getContainer()->get(MemberRepository::class)->findAll();
    }
}

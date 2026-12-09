<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Command\HoldsRunLockTrait;
use App\Entity\Decision\Member;
use App\Exception\Scim\ScimException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimOperation;
use App\Service\Scim\UserScimMapper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

use function array_diff;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function preg_match;
use function preg_replace;
use function sprintf;

/**
 * Brings the SCIM source in line with the local state, unconditionally: every projected member
 * and every group is pushed, which is idempotent and repairs whatever a register write never
 * touched and whatever the source changed out of band. The nightly run sits an hour after
 * `app:decision:generate`, whose rebuild rewrites the projection.
 *
 * Deactivation of members the register no longer holds happens here, from the source's own
 * listing: a hard-deleted member leaves no projection row to store the deactivation on, and the
 * listing check is idempotent without one. Nothing is ever removed from the source: an object
 * that is ours by scheme or identifier but has no local row is reported as an orphan, because a
 * SCIM DELETE removes the underlying Authentik object and group correlation is tenant-wide, so a
 * delete can destroy a group radix does not own.
 */
#[AsCommand(
    name: 'app:scim:reconcile',
    description: 'Push every user and group, and deactivate accounts of members the register no longer holds.',
)]
#[AsCronTask(
    expression: '0 2 * * *',
    transports: 'maintenance',
)]
final class ReconcileCommand extends Command
{
    use HoldsRunLockTrait;

    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly MemberRepository $memberRepository,
        private readonly GroupRepository $groupRepository,
        private readonly ScimGroupResolver $groupResolver,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly bool $scimEnabled,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what the run would do without dispatching or patching.',
            )
            ->addOption(
                'type',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Limit the run to a kind of object',
                [
                    'user',
                    'group',
                ],
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        return $this->runExclusively(
            $output,
            fn (): int => $this->executeExclusively(
                $input,
                $output,
            ),
        );
    }

    private function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        if (!$this->scimEnabled) {
            $output->writeln('SCIM is disabled; nothing to reconcile.');

            return Command::SUCCESS;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $types = $input->getOption('type');
        if (
            [] !== array_diff(
                $types,
                [
                    'user',
                    'group',
                ],
            )
        ) {
            $output->writeln('<error>--type may only be "user" and "group".</error>');

            return Command::INVALID;
        }

        $pushedUsers = 0;
        $pushedGroups = 0;
        $deactivated = 0;
        $orphans = [];

        if (
            in_array(
                'user',
                $types,
                true,
            )
        ) {
            $pushedUsers = $this->pushUsers(
                $dryRun,
            );

            [
                $deactivated,
                $userOrphans,
            ] = $this->reconcileUsers(
                $dryRun,
                $output,
            );
            $orphans = [
                ...$orphans,
                ...$userOrphans,
            ];
        }

        if (
            in_array(
                'group',
                $types,
                true,
            )
        ) {
            $pushedGroups = $this->pushGroups(
                $dryRun,
            );

            $groupOrphans = $this->reconcileGroups(
                $output,
            );
            $orphans = [
                ...$orphans,
                ...$groupOrphans,
            ];
        }

        $this->reportOrphans(
            $output,
            $orphans,
        );

        $output->writeln($this->summaryLine(
            $pushedUsers,
            $pushedGroups,
            $deactivated,
            $dryRun,
        ));

        return Command::SUCCESS;
    }

    /**
     * Dispatches the account sync of every projected member. The handler pushes unconditionally:
     * a POST adopts by user name, a PUT updates the object the member's SCIM id names.
     */
    private function pushUsers(bool $dryRun): int
    {
        $count = 0;
        foreach ($this->memberRepository->findAll() as $member) {
            if (!$dryRun) {
                $this->messageBus->dispatch(new SyncUserMessage($member->lidnr));
            }

            ++$count;
        }

        return $count;
    }

    /**
     * Deactivates the accounts of members the register no longer holds, from the source's own
     * listing: the user name follows the sync scheme, the membership number is not in the
     * register, and the listed account is still active. An account that is already inactive is a
     * parked account of a gone member and is reported as an orphan instead, never patched again.
     *
     * @return array{0: int, 1: list<string>} the deactivated count and the parked account names
     */
    private function reconcileUsers(
        bool $dryRun,
        OutputInterface $output,
    ): array {
        $localLidnrs = array_map(
            static fn (Member $member): int => $member->lidnr,
            $this->memberRepository->findAll(),
        );

        $deactivated = 0;
        $orphans = [];
        foreach ($this->client->listUsers() as $user) {
            if (
                null === $user->remoteId
                || !UserScimMapper::isSyncUserName(
                    (string) $user->userName,
                )
                || 1 !== preg_match(
                    UserScimMapper::USER_NAME_PATTERN,
                    (string) $user->userName,
                    $matches,
                )
            ) {
                continue;
            }

            $lidnr = (int) $matches[1];
            if (
                in_array(
                    $lidnr,
                    $localLidnrs,
                    true,
                )
            ) {
                continue;
            }

            if (!$user->active) {
                $orphans[] = (string) $user->userName;

                continue;
            }

            $output->writeln(sprintf(
                '    account %s: the member is gone from the register; the account is deactivated',
                (string) $user->userName,
            ));
            if ($dryRun) {
                ++$deactivated;

                continue;
            }

            try {
                $this->client->patchUser(
                    $user->remoteId,
                    [
                        ScimOperation::replace(
                            'active',
                            false,
                        ),
                    ],
                );
            } catch (ScimException $exception) {
                // One unreachable account does not stop the run; the next nightly run retries,
                // because the listing check is the idempotent marker.
                $this->logger->warning(
                    'SCIM reconciliation could not deactivate {userName}: {reason}',
                    [
                        'userName' => (string) $user->userName,
                        'reason' => $exception->getMessage(),
                    ],
                );

                continue;
            }

            ++$deactivated;
        }

        if (0 !== $deactivated) {
            $this->logger->info(
                'SCIM reconciliation deactivated {count} account(s) of members the register no longer holds.',
                ['count' => $deactivated],
            );
        }

        return [
            $deactivated,
            $orphans,
        ];
    }

    /**
     * Dispatches the sync of every group: the local-only drops the projection has and the custom
     * groups the group table holds. The handler pushes unconditionally, creates a missing local-
     * only row on the first push, and adopts whatever the source still manages for the group's
     * identifier.
     */
    private function pushGroups(bool $dryRun): int
    {
        $sourceKeys = $this->groupSourceKeys();

        foreach ($sourceKeys as $sourceKey) {
            if ($dryRun) {
                continue;
            }

            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }

        return count($sourceKeys);
    }

    /**
     * Reports the remote groups that are ours by identifier but belong to no local group: a
     * custom group deleted through the administration, or a drop whose row no longer resolves.
     * They are left untouched — a SCIM DELETE removes the underlying Authentik object, and group
     * correlation is tenant-wide, so a delete can destroy a group radix does not own.
     *
     * @return list<string> the orphaned external identifiers
     */
    private function reconcileGroups(OutputInterface $output): array
    {
        $localExternalIds = [];
        foreach ($this->groupSourceKeys() as $sourceKey) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                continue;
            }

            $localExternalIds[$resolved->externalId] = true;
        }

        foreach ($this->groupRepository->findAll() as $group) {
            if ($group->localOnly) {
                continue;
            }

            $localExternalIds[ScimGroupKey::customExternalId(
                (int) $group->id,
            )] = true;
        }

        $orphans = [];
        foreach ($this->client->listGroups() as $group) {
            if (
                null === $group->externalId
                || !ScimGroupKey::isOurs(
                    (string) $group->externalId,
                )
                || isset($localExternalIds[(string) $group->externalId])
            ) {
                continue;
            }

            $orphans[] = $this->printable(
                (string) $group->externalId,
            );
        }

        return $orphans;
    }

    /**
     * The source keys of every local-only group the projection has and every custom group the
     * group table holds, without duplicates.
     *
     * @return list<string>
     */
    private function groupSourceKeys(): array
    {
        $keys = $this->groupResolver->allSourceKeys();
        foreach ($this->groupRepository->findAll() as $group) {
            if (null === $group->sourceKey) {
                continue;
            }

            $keys[] = $group->sourceKey;
        }

        return array_values(array_unique($keys));
    }

    /**
     * A console line must not carry an escape sequence a remote object supplied.
     */
    private function printable(string $value): string
    {
        return preg_replace(
            '/[^\x20-\x7E]/',
            '?',
            $value,
        ) ?? '';
    }

    /**
     * @param list<string> $orphans
     */
    private function reportOrphans(
        OutputInterface $output,
        array $orphans,
    ): void {
        if ([] === $orphans) {
            return;
        }

        $output->writeln(sprintf(
            'Orphans on the source (left untouched; deletion is a policy decision): %s',
            sprintf(
                '%d: %s',
                count($orphans),
                implode(
                    ', ',
                    array_slice(
                        $orphans,
                        0,
                        20,
                    ),
                ),
            ),
        ));

        $this->logger->warning(
            'SCIM reconciliation found orphans on the source; they are left untouched: {orphans}',
            ['orphans' => $orphans],
        );
    }

    private function summaryLine(
        int $users,
        int $groups,
        int $deactivated,
        bool $dryRun,
    ): string {
        $line = sprintf(
            '%s %d user%s and %d group%s.',
            $dryRun ? 'would dispatch' : 'Dispatched',
            $users,
            1 === $users ? '' : 's',
            $groups,
            1 === $groups ? '' : 's',
        );

        if (0 === $deactivated) {
            return $line;
        }

        return $line . sprintf(
            ' %s %d account%s of member%s the register no longer holds.',
            $dryRun ? 'would deactivate' : 'Deactivated',
            $deactivated,
            1 === $deactivated ? '' : 's',
            1 === $deactivated ? '' : 's',
        );
    }
}

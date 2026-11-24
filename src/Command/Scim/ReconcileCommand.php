<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Command\HoldsRunLockTrait;
use App\Entity\Decision\Member;
use App\Entity\User\Enums\ScimLocalTypes;
use App\Entity\User\ScimRemoteLink;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\User\ScimRemoteLinkRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\GroupScimSource;
use App\Service\Scim\ResolvedScimGroupRef;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimUser;
use App\Service\Scim\UserScimMapper;
use App\Service\Scim\UserScimSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

use function array_diff;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function preg_match;
use function preg_replace;
use function sort;
use function sprintf;

/**
 * Brings the SCIM source and the local state in line with each other. The ordinary sync covers
 * what a register write touched; this covers the rest (a remote object changed out of band, a
 * lost link, a payload that changed through a path that does not dispatch). The nightly run sits
 * an hour after `app:decision:generate`, whose rebuild rewrites the projection.
 *
 * The comparison is against the lists the source returns, not the link table alone: an unchanged
 * payload hash is still compared field by field, because a change on the source side is drift.
 * Drift is repaired by dispatching the ordinary sync messages, so this run makes only the list
 * requests. Nothing is ever removed from the source: an object that matches no local user or
 * group is logged as an orphan; a link whose remote object is gone is dropped first, so the
 * dispatched sync recreates the object.
 */
#[AsCommand(
    name: 'app:scim:reconcile',
    description: 'Diff the local users and groups against the SCIM source and dispatch the repair syncs.',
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
        private readonly UserScimMapper $userMapper,
        private readonly GroupScimMapper $groupMapper,
        private readonly MemberRepository $memberRepository,
        private readonly ScimRemoteLinkRepository $linkRepository,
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
                'Report the drift without dispatching any sync.',
            )
            ->addOption(
                'full',
                null,
                InputOption::VALUE_NONE,
                'Dispatch a sync for every user and group; the per-object hash skip still applies, so '
                . 'stale links need a diff run.',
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
        $full = (bool) $input->getOption('full');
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

        $counts = [
            'user' => 0,
            'group' => 0,
        ];
        $dispatchedLidnrs = [];
        $pending = [];
        $dispatch = static function (
            object $message,
            string $kind,
        ) use (
            $dryRun,
            &$counts,
            &$dispatchedLidnrs,
            &$pending,
        ): void {
            // A member without a link shows up in the user diff and again in the membership of
            // every group the member is in; one user sync repairs all of it.
            if ($message instanceof SyncUserMessage) {
                if (
                    in_array(
                        $message->getLidnr(),
                        $dispatchedLidnrs,
                        true,
                    )
                ) {
                    return;
                }

                $dispatchedLidnrs[] = $message->getLidnr();
            }

            if (!$dryRun) {
                $pending[] = $message;
            }

            ++$counts[$kind];
        };

        $staleLinks = [];
        $driftedLinks = [];

        if (
            $full
            && in_array(
                'user',
                $types,
                true,
            )
        ) {
            foreach ($this->memberRepository->findAll() as $member) {
                $dispatch(new SyncUserMessage($member->lidnr), 'user');
            }
        } else {
            $orphans = $this->reconcileUsers(
                $dispatch,
                $output,
                $staleLinks,
                $driftedLinks,
            );
            $this->reportOrphans(
                $output,
                $orphans,
            );
        }

        if (
            in_array(
                'group',
                $types,
                true,
            )
        ) {
            if ($full) {
                foreach ($this->groupResolver->allGroupRefs() as $ref) {
                    $dispatch(new SyncGroupMessage(
                        $ref->localType,
                        $ref->localId,
                    ), 'group');
                }
            } else {
                $orphans = $this->reconcileGroups(
                    $dispatch,
                    $output,
                    $staleLinks,
                    $driftedLinks,
                );
                $this->reportOrphans(
                    $output,
                    $orphans,
                );
            }
        }

        $this->dropStaleLinks(
            $staleLinks,
            $dryRun,
            $output,
        );
        $this->invalidateDriftedLinks(
            $driftedLinks,
            $dryRun,
            $output,
        );

        // The stale links are dropped and the drifted hashes invalidated before the repairs are
        // dispatched: the handlers rely on the link table and skip an unchanged hash, so a sync
        // dispatched before this would take the skip path and the repair would wait for the next run.
        foreach ($pending as $message) {
            $this->messageBus->dispatch($message);
        }

        $output->writeln(
            $this->summaryLine(
                $counts['user'],
                $counts['group'],
                $dryRun,
            ),
        );

        return Command::SUCCESS;
    }

    /**
     * @param callable(object, string): void $dispatch
     * @param list<ScimRemoteLink>           $staleLinks
     * @param list<ScimRemoteLink>           $driftedLinks
     *
     * @return list<string> The user names of the remote users that belong to no local member
     */
    private function reconcileUsers(
        callable $dispatch,
        OutputInterface $output,
        array &$staleLinks,
        array &$driftedLinks,
    ): array {
        $remote = [];
        foreach ($this->client->listUsers() as $user) {
            if (null === $user->remoteId) {
                continue;
            }

            $remote[$user->remoteId] = $user;
        }

        $userLinks = $this->linksOf(ScimLocalTypes::User);
        $localMembers = $this->memberRepository->findAll();
        $localLidnrs = array_map(
            static fn (Member $member): int => $member->lidnr,
            $localMembers,
        );

        foreach ($localMembers as $member) {
            $lidnr = $member->lidnr;
            $scimUser = $this->userMapper->map(UserScimSource::fromMember($member));

            $link = $userLinks[$lidnr] ?? null;
            $remoteUser = null !== $link
                ? ($remote[$link->remoteId] ?? null)
                : null;
            $hashUnchanged = null !== $link && $scimUser->payloadHash() === $link->payloadHash;
            $contentDrift = $hashUnchanged
                && null !== $remoteUser
                && !$this->userMatchesSource(
                    $scimUser,
                    $remoteUser,
                );
            if (
                null !== $link
                && $hashUnchanged
                && null !== $remoteUser
                && false === $contentDrift
            ) {
                continue;
            }

            $output->writeln(sprintf(
                '    member %d: %s',
                $lidnr,
                $this->driftDescription(
                    $link,
                    $remote,
                    $contentDrift,
                ),
            ));
            if (
                null !== $link
                && !isset($remote[$link->remoteId])
            ) {
                $staleLinks[] = $link;
            }

            if (
                null !== $link
                && $contentDrift
            ) {
                $driftedLinks[] = $link;
            }

            $dispatch(new SyncUserMessage($lidnr), 'user');
        }

        // A link for a member the register no longer holds is deactivated once. The deactivated
        // payload hash is the marker that keeps the next nightly run from repeating the patch.
        foreach ($userLinks as $lidnr => $link) {
            if (
                in_array(
                    $lidnr,
                    $localLidnrs,
                    true,
                )
                || $link->payloadHash === $this->userMapper->deactivated($lidnr)->payloadHash()
            ) {
                continue;
            }

            $output->writeln(sprintf(
                '    member %d: the member is gone from the register; the account is deactivated',
                $lidnr,
            ));
            $dispatch(new SyncUserMessage($lidnr), 'user');
        }

        // Only names in our own scheme can be ours; the source also lists the Authentik's native
        // accounts, and the sync must never touch them. A linked account is ours even when its
        // member is gone: the link was deliberately kept to keep the account deactivated.
        $linkedRemoteIds = array_values(array_map(
            static fn (ScimRemoteLink $link): string => $link->remoteId,
            $userLinks,
        ));
        $orphans = [];
        foreach ($remote as $user) {
            if (
                1 !== preg_match(
                    UserScimMapper::USER_NAME_PATTERN,
                    (string) $user->userName,
                    $matches,
                )
                || in_array(
                    (int) $matches[1],
                    $localLidnrs,
                    true,
                )
                || in_array(
                    $user->remoteId,
                    $linkedRemoteIds,
                    true,
                )
            ) {
                continue;
            }

            $orphans[] = (string) $user->userName;
        }

        return $orphans;
    }

    /**
     * @param callable(object, string): void $dispatch
     * @param list<ScimRemoteLink>           $staleLinks
     * @param list<ScimRemoteLink>           $driftedLinks
     *
     * @return list<string> The external identifiers of the remote groups that belong to no local group
     */
    private function reconcileGroups(
        callable $dispatch,
        OutputInterface $output,
        array &$staleLinks,
        array &$driftedLinks,
    ): array {
        $remote = [];
        foreach ($this->client->listGroups() as $group) {
            if (null === $group->remoteId) {
                continue;
            }

            $remote[$group->remoteId] = $group;
        }

        $groupLinks = $this->linksOfGroup();
        $resolvedKeys = [];
        foreach ($this->groupResolver->allGroupRefs() as $ref) {
            $localGroup = $this->groupResolver->resolve(
                $ref->localType,
                $ref->localId,
            );
            if (null === $localGroup) {
                continue;
            }

            $resolvedKeys[$ref->localType->value . ':' . $ref->localId] = true;

            $remoteIds = $this->linkRepository->findUserRemoteIds(
                $localGroup->memberLidnrs,
            );
            $memberRemoteIds = array_values($remoteIds);
            $unlinked = array_diff(
                $localGroup->memberLidnrs,
                array_keys($remoteIds),
            );

            if ([] !== $unlinked) {
                // A member without a link cannot be put in the group: the user sync goes first,
                // and it re-triggers this group's membership once the link exists.
                foreach ($unlinked as $lidnr) {
                    $dispatch(new SyncUserMessage((int) $lidnr), 'user');
                }

                $output->writeln(sprintf(
                    '    %s %s: %d member%s without a link yet; the membership sync follows their user sync%s.',
                    $ref->localType->value,
                    $ref->localId,
                    count($unlinked),
                    1 === count($unlinked) ? ' is' : 's are',
                    1 === count($unlinked) ? 's' : '',
                ));
                $dispatch(new SyncGroupMessage(
                    $ref->localType,
                    $ref->localId,
                ), 'group');

                continue;
            }

            $scimGroup = $this->groupMapper->map(
                GroupScimSource::from(
                    $localGroup,
                    $memberRemoteIds,
                ),
            );

            $link = $this->linkFor($ref);
            $remoteGroup = null !== $link
                ? ($remote[$link->remoteId] ?? null)
                : null;
            $hashUnchanged = null !== $link && $scimGroup->payloadHash() === $link->payloadHash;
            $contentDrift = $hashUnchanged
                && null !== $remoteGroup
                && !$this->groupMatchesSource(
                    $scimGroup,
                    $remoteGroup,
                );
            if (
                null !== $link
                && $hashUnchanged
                && null !== $remoteGroup
                && false === $contentDrift
            ) {
                continue;
            }

            $output->writeln(sprintf(
                '    %s %s: %s',
                $ref->localType->value,
                $ref->localId,
                $this->driftDescription(
                    $link,
                    $remote,
                    $contentDrift,
                ),
            ));
            if (
                null !== $link
                && !isset($remote[$link->remoteId])
            ) {
                $staleLinks[] = $link;
            }

            if (
                null !== $link
                && $contentDrift
            ) {
                $driftedLinks[] = $link;
            }

            $dispatch(new SyncGroupMessage(
                $ref->localType,
                $ref->localId,
            ), 'group');
        }

        // A linked group whose local group no longer resolves is a leftover of a foundation
        // annulled away: the source still holds the group, and nothing manages it.
        $orphans = [];
        foreach ($groupLinks as $key => $link) {
            if (
                isset($resolvedKeys[$key])
                || !isset($remote[$link->remoteId])
            ) {
                continue;
            }

            $orphans[] = $this->printable(
                (string) ($remote[$link->remoteId]->externalId ?? $key),
            );
        }

        // A group with an external identifier that no local group produces is an orphan; the
        // Authentik's native groups have none.
        $linkedRemoteIds = array_values(array_map(
            static fn (ScimRemoteLink $link): string => $link->remoteId,
            $groupLinks,
        ));
        foreach ($remote as $group) {
            if (
                null === $group->externalId
                || in_array(
                    $group->remoteId,
                    $linkedRemoteIds,
                    true,
                )
                || ScimGroupKey::isOurs((string) $group->externalId)
            ) {
                continue;
            }

            $orphans[] = $this->printable((string) $group->externalId);
        }

        return $orphans;
    }

    /**
     * @return array<string, ScimRemoteLink> a key of localType:localId to link
     */
    private function linksOfGroup(): array
    {
        $links = [];
        foreach ($this->linkRepository->findAll() as $link) {
            if (ScimLocalTypes::User === $link->localType) {
                continue;
            }

            $links[$link->localType->value . ':' . $link->localId] = $link;
        }

        return $links;
    }

    private function linkFor(ResolvedScimGroupRef $ref): ?ScimRemoteLink
    {
        return $this->linkRepository->findByLocal(
            $ref->localType,
            $ref->localId,
        );
    }

    /**
     * @return array<int, ScimRemoteLink> local identifier to link
     */
    private function linksOf(ScimLocalTypes $type): array
    {
        $links = [];
        foreach ($this->linkRepository->findAll() as $link) {
            if ($link->localType !== $type) {
                continue;
            }

            $links[(int) $link->localId] = $link;
        }

        return $links;
    }

    /**
     * @param list<ScimRemoteLink> $staleLinks
     */
    private function dropStaleLinks(
        array $staleLinks,
        bool $dryRun,
        OutputInterface $output,
    ): void {
        $count = count($staleLinks);
        if (0 === $count) {
            return;
        }

        if ($dryRun) {
            $output->writeln(sprintf(
                'Dry run; would drop %d stale link%s for object%s gone from the source.',
                $count,
                1 === $count ? '' : 's',
                1 === $count ? '' : 's',
            ));

            return;
        }

        $this->linkRepository->drop($staleLinks);
        $this->logger->info(
            'SCIM reconciliation dropped {count} stale link(s); the dispatched sync recreates the remote object.',
            ['count' => $count],
        );
    }

    /**
     * Clears the payload hash of the links the source changed, so the dispatched sync pushes the
     * local state instead of taking the unchanged-hash skip.
     *
     * @param list<ScimRemoteLink> $links
     */
    private function invalidateDriftedLinks(
        array $links,
        bool $dryRun,
        OutputInterface $output,
    ): void {
        $count = count($links);
        if (0 === $count) {
            return;
        }

        if ($dryRun) {
            $output->writeln(sprintf(
                'Dry run; would invalidate the payload hash of %d link%s the source changed.',
                $count,
                1 === $count ? '' : 's',
            ));

            return;
        }

        $this->linkRepository->invalidatePayloadHash($links);
        $this->logger->info(
            'SCIM reconciliation invalidated the payload hash of {count} link(s); the dispatched sync pushes again.',
            ['count' => $count],
        );
    }

    /**
     * @param array<string, object> $remote
     */
    private function driftDescription(
        ?ScimRemoteLink $link,
        array $remote,
        bool $contentDrift,
    ): string {
        if (null === $link) {
            return 'no link to the source';
        }

        if (!isset($remote[$link->remoteId])) {
            return 'the remote object is gone from the source';
        }

        return $contentDrift
            ? 'the source changed what was last synced'
            : 'the payload differs from what was last synced';
    }

    /**
     * The fields the source must not have changed out of band, compared against the payload a
     * sync would send. The user name is part of the comparison because a rename would also
     * hide the object from the orphan scan, which only recognises the `m<lidnr>` scheme. The
     * email comparison looks at the primary address on each side: the payload carries the
     * member's private address alongside it, and only the primary is the one the legacy systems
     * look the member up by.
     */
    private function userMatchesSource(
        ScimUser $local,
        ScimUser $remote,
    ): bool {
        if (
            $local->userName !== $remote->userName
            || $local->active !== $remote->active
            || $local->givenName !== $remote->givenName
            || $local->familyName !== $remote->familyName
        ) {
            return false;
        }

        return $this->primaryEmail($local) === $this->primaryEmail($remote);
    }

    private function primaryEmail(ScimUser $user): ?string
    {
        foreach ($user->emails as $email) {
            if ($email->primary) {
                return $email->value;
            }
        }

        return null;
    }

    /**
     * The membership runs on sorted copies: the list order is the source's, and a reorder of
     * the same members is not drift.
     */
    private function groupMatchesSource(
        ScimGroup $local,
        ScimGroup $remote,
    ): bool {
        if (
            $local->displayName !== $remote->displayName
            || $local->externalId !== $remote->externalId
        ) {
            return false;
        }

        $localMembers = $local->memberRemoteIds;
        $remoteMembers = $remote->memberRemoteIds;
        sort($localMembers);
        sort($remoteMembers);

        return $localMembers === $remoteMembers;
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
        bool $dryRun,
    ): string {
        $line = sprintf(
            '%d user%s and %d group%s.',
            $users,
            1 === $users ? '' : 's',
            $groups,
            1 === $groups ? '' : 's',
        );

        return $dryRun
            ? 'Dry run; would dispatch ' . $line
            : 'Dispatched ' . $line;
    }
}

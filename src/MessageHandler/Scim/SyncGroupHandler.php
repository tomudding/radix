<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\GroupScimSource;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_diff;
use function array_keys;
use function array_values;
use function count;

/**
 * Brings one group and its membership in line with the local state. The message carries the
 * group's source key only, so a redelivery arrives at the same result as the original. A
 * derived group is resolved from the projection on each run: that is where the body, board and
 * status groups get their membership. Its row keeps the display name and the SCIM state; a
 * custom group pushes its stored membership. Every dispatched message pushes the full state,
 * which is idempotent and repairs what the source changed out of band. A member without an SCIM
 * id cannot be named in a group's membership: a sync of that member is dispatched instead, and
 * that handler syncs this group again once the id exists.
 */
#[AsMessageHandler]
class SyncGroupHandler
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly GroupScimMapper $mapper,
        private readonly ScimGroupResolver $groupResolver,
        private readonly GroupRepository $groupRepository,
        private readonly MemberRepository $memberRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly bool $scimEnabled,
    ) {
    }

    public function __invoke(SyncGroupMessage $message): void
    {
        $sourceKey = $message->getSourceKey();

        if (!$this->scimEnabled) {
            $this->logger->debug(
                'SCIM is disabled; group {sourceKey} is not synced.',
                ['sourceKey' => $sourceKey],
            );

            return;
        }

        $group = $this->groupRepository->findOneBy(
            [
                'sourceKey' => $sourceKey,
            ],
        );
        if (null === $group) {
            // A derived group gets its row on the first push. A custom group's row is never
            // missing (it is created and deleted through the administration), so a message for
            // its key after the row is gone is a late message, and the reconciliation reports
            // the remote object.
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                $this->logger->debug(
                    'SCIM group sync skipped; source key {sourceKey} resolves to no group.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            $group = $this->groupResolver->groupFor(
                $sourceKey,
                $resolved->displayName,
            );
            if (null === $group) {
                $this->logger->debug(
                    'SCIM group sync skipped; source key {sourceKey} names no local group.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            $this->entityManager->persist($group);
            $this->entityManager->flush();
        }

        if ($group->derived) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                // The group no longer resolves; the row stays, and the reconciliation reports
                // the remote object if the source still holds it.
                $this->logger->debug(
                    'SCIM group sync skipped; {sourceKey} no longer resolves.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            // The pushed name is the resolver's, so a body renamed by an abrogation is pushed
            // under its new name and the row shows what the source holds.
            $group->displayName = $resolved->displayName;
            $displayName = $resolved->displayName;
            $externalId = $resolved->externalId;
            $memberLidnrs = $resolved->memberLidnrs;
        } else {
            $displayName = $group->displayName;
            $externalId = ScimGroupKey::customExternalId(
                (int) $group->id,
            );
            $memberLidnrs = $this->groupRepository->findMemberLidnrs($group);
        }

        $remoteIds = $this->memberRepository->findScimIds($memberLidnrs);
        $missing = array_diff(
            $memberLidnrs,
            array_keys($remoteIds),
        );
        if ([] !== $missing) {
            // A member without an SCIM id cannot be put in the group: the user sync goes first,
            // and it re-triggers this group's membership once the id exists.
            foreach ($missing as $lidnr) {
                $this->messageBus->dispatch(new SyncUserMessage($lidnr));
            }

            $this->logger->debug(
                'SCIM group sync of {sourceKey} is deferred; {count} member(s) have no SCIM id yet.',
                [
                    'sourceKey' => $sourceKey,
                    'count' => count($missing),
                ],
            );

            return;
        }

        $scimGroup = $this->mapper->map(
            new GroupScimSource(
                displayName: $displayName,
                externalId: $externalId,
                memberRemoteIds: array_values($remoteIds),
            ),
        );

        try {
            $remoteId = $this->sync(
                $group,
                $scimGroup,
            );
        } catch (ScimException $exception) {
            // The error is recorded in the Messenger failed transport and the logs, not on the
            // group: a failed push leaves the SCIM id as it was.
            $this->logger->warning(
                'SCIM group sync failed for {sourceKey} (remote id {remoteId}): {reason}',
                [
                    'sourceKey' => $sourceKey,
                    'remoteId' => $group->scimId,
                    'reason' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }

        if (null === $remoteId) {
            $this->logger->error(
                'The SCIM source returned success without a remote id for {sourceKey}.',
                ['sourceKey' => $sourceKey],
            );

            return;
        }

        $group->scimId = $remoteId;
        $group->setScimSyncedAt();
        $this->entityManager->flush();

        $this->logger->info(
            'SCIM group {sourceKey} is in sync with remote id {remoteId}.',
            [
                'sourceKey' => $sourceKey,
                'remoteId' => $remoteId,
            ],
        );
    }

    /**
     * Pushes the full state, updating the object with the stored SCIM id or creating it when
     * there is no id yet. A stored id whose remote object is gone is dropped, and the create
     * adopts whatever object the source still manages for this identifier.
     */
    private function sync(
        Group $group,
        ScimGroup $scimGroup,
    ): ?string {
        if (null !== $group->scimId) {
            try {
                return $this->client->updateGroup(
                    $group->scimId,
                    $scimGroup,
                )->remoteId;
            } catch (ScimNotFoundException) {
                // The remote object is gone; the stored id is stale. Drop it, and the create
                // below adopts whatever the source still manages for this identifier.
                $group->scimId = null;
                $this->entityManager->flush();
            }
        }

        return $this->client->createGroup($scimGroup)->remoteId;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Database\Decision as LedgerDecision;
use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Database\SubDecision;
use App\Entity\Database\SubDecision\Annulment;
use App\Entity\Database\SubDecision\Board\Discharge as BoardDischarge;
use App\Entity\Database\SubDecision\Board\Installation as BoardInstallation;
use App\Entity\Database\SubDecision\Board\Release as BoardRelease;
use App\Entity\Database\SubDecision\Discharge;
use App\Entity\Database\SubDecision\Foundation;
use App\Entity\Database\SubDecision\FoundationReference;
use App\Entity\Database\SubDecision\Installation;
use App\Entity\Database\SubDecision\Key\Granting as KeyGranting;
use App\Entity\Database\SubDecision\Key\Withdrawal as KeyWithdrawal;
use App\Entity\Decision\SubDecision\Foundation as DecisionFoundation;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\User\GroupRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dispatches the SCIM sync messages, either for a register write or on an administrator's
 * request from the sync page. Every handler re-reads the state itself, so only identifiers
 * travel: a member's lidnr, or a group's source key.
 *
 * A body write dispatches the body group and the function group of the function it changes; a
 * board write dispatches the board groups the change affects, including the function group of
 * the member it names; a key grant or withdrawal dispatches the fixed keyholders group.
 * Individual per-year board groups are left to the reconciliation, which enumerates every year;
 * a dispatch only needs the current and recent groups to stay current. The administrator's
 * requests reuse the same messages: a per-object sync for one body or member, or the full sweep
 * that dispatches every member and group the projection and the group table have.
 */
final readonly class ScimSyncDispatcher
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private MemberRepository $memberRepository,
        private GroupRepository $groupRepository,
        private ScimGroupResolver $groupResolver,
        private bool $scimEnabled,
    ) {
    }

    /**
     * A member's data has changed, or the member has come into existence; sync the account.
     */
    public function memberChanged(int $lidnr): void
    {
        if (!$this->scimEnabled) {
            return;
        }

        $this->messageBus->dispatch(new SyncUserMessage($lidnr));
    }

    /**
     * A member has been removed from the register.
     *
     * The account itself is left to the nightly reconciliation, which deactivates it from the
     * source's own listing. The groups the member was in are passed in, read before the
     * deletion removes the member from the projection, and are synced again so the member is
     * removed from them at once.
     *
     * @param list<string> $refs
     */
    public function memberRemoved(array $refs): void
    {
        if (!$this->scimEnabled) {
            return;
        }

        foreach ($refs as $ref) {
            $this->messageBus->dispatch(new SyncGroupMessage($ref));
        }
    }

    /**
     * The group source keys a member belongs to, read before a deletion removes the member from
     * the projection.
     *
     * @return list<string>
     */
    public function refsForMember(int $lidnr): array
    {
        if (!$this->scimEnabled) {
            return [];
        }

        return $this->groupResolver->refsForMember($lidnr);
    }

    /**
     * A subdecision has been written to the register; sync the bodies and boards its projection
     * touches.
     */
    public function subDecisionChanged(SubDecision $subDecision): void
    {
        if (!$this->scimEnabled) {
            return;
        }

        foreach ($this->affectedFoundations($subDecision) as $foundation) {
            $this->messageBus->dispatch(new SyncGroupMessage(
                $this->projectionHash($foundation),
            ));
        }

        $seen = [];
        foreach ($this->bodyFunctionRefs($subDecision) as $ref) {
            if (InstallationFunctions::InactiveMember === $ref['function']) {
                $sourceKey = $ref['hash'] . ScimGroupResolver::BODY_INACTIVE_SUFFIX;
            } else {
                $sourceKey = ScimGroupResolver::bodyFunctionKey(
                    $ref['hash'],
                    $ref['function'],
                );
            }

            if (isset($seen[$sourceKey])) {
                continue;
            }

            $seen[$sourceKey] = true;
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }

        // A key grant or withdrawal changes the keyholders, so the fixed keyholders group is
        // dispatched too.
        if (
            $subDecision instanceof KeyGranting
            || $subDecision instanceof KeyWithdrawal
        ) {
            $this->messageBus->dispatch(new SyncGroupMessage(
                ScimGroupResolver::STATUS_KEYHOLDERS,
            ));
        }

        if (!$this->touchesBoard($subDecision)) {
            return;
        }

        foreach (
            [
                ScimGroupResolver::BOARD_CURRENT,
                ScimGroupResolver::BOARD_RECENT,
            ] as $boardKey
        ) {
            $this->messageBus->dispatch(new SyncGroupMessage($boardKey));
        }

        foreach ($this->boardFunctionKeys($subDecision) as $functionKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($functionKey));
        }
    }

    /**
     * The board function groups a subdecision's projection changes. An installation puts its
     * member into the function's current group; a release moves them to the released-but-
     * undischarged group; a discharge empties both. An annulment names no installation, so its
     * function groups are left to the reconciliation.
     *
     * @return list<string>
     */
    private function boardFunctionKeys(SubDecision $subDecision): array
    {
        if ($subDecision instanceof BoardInstallation) {
            return [
                ScimGroupResolver::boardFunctionKey($subDecision->function),
            ];
        }

        if ($subDecision instanceof BoardRelease) {
            return [
                ScimGroupResolver::boardFunctionKey($subDecision->installation->function)
                . ScimGroupResolver::BOARD_FUNCTION_PLUS_SUFFIX,
            ];
        }

        if ($subDecision instanceof BoardDischarge) {
            $functionKey = ScimGroupResolver::boardFunctionKey($subDecision->installation->function);

            return [
                $functionKey,
                $functionKey . ScimGroupResolver::BOARD_FUNCTION_PLUS_SUFFIX,
            ];
        }

        return [];
    }

    /**
     * The body function groups a subdecision's projection changes. The InactiveMember function
     * is dispatched as the body's inactive group; every other function has a group of its own.
     * An annulment names no installation, so its function groups come from its target's
     * subdecisions.
     *
     * @return list<array{hash: string, function: InstallationFunctions}>
     */
    private function bodyFunctionRefs(SubDecision $subDecision): array
    {
        if ($subDecision instanceof Annulment) {
            $refs = [];
            foreach ($subDecision->target->getSubdecisions() as $child) {
                $refs = [
                    ...$refs,
                    ...$this->bodyFunctionRefs($child),
                ];
            }

            return $refs;
        }

        $function = match (true) {
            $subDecision instanceof Installation => $subDecision->function,
            $subDecision instanceof Discharge => $subDecision->installation->function,
            default => null,
        };
        if (
            null === $function
            || InstallationFunctions::Member === $function
        ) {
            return [];
        }

        $foundation = $this->foundationOf($subDecision);
        if (null === $foundation) {
            return [];
        }

        return [
            [
                'hash' => $this->projectionHash($foundation),
                'function' => $function,
            ],
        ];
    }

    /**
     * Syncs one body and every group it owns, by its foundation hash, the same identifier a body
     * write dispatches.
     */
    public function syncBody(string $foundationHash): void
    {
        if (!$this->scimEnabled) {
            return;
        }

        foreach ($this->groupResolver->refsForBody($foundationHash) as $sourceKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }
    }

    /**
     * The full sweep an administrator asks for: every member, every derived group the projection
     * has, and every custom group the group table stores. Every push is unconditional, so the
     * sweep repairs whatever a register write never touched.
     */
    public function syncAll(): void
    {
        if (!$this->scimEnabled) {
            return;
        }

        foreach ($this->memberRepository->findAll() as $member) {
            $this->messageBus->dispatch(new SyncUserMessage($member->lidnr));
        }

        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }

        foreach ($this->groupRepository->findCustomSourceKeys() as $sourceKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }
    }

    private function touchesBoard(SubDecision $subDecision): bool
    {
        return $subDecision instanceof BoardInstallation
            || $subDecision instanceof BoardDischarge
            || $subDecision instanceof BoardRelease
            || $subDecision instanceof Annulment;
    }

    /**
     * The foundations a subdecision's projection touches.
     *
     * An annulment reverts the projection of its target decision, so the touched foundations are
     * those of the target decision's subdecisions; an annulment of an annulment reverts them
     * again, hence the recursion.
     *
     * @return list<Foundation>
     */
    private function affectedFoundations(SubDecision $subDecision): array
    {
        if ($subDecision instanceof Annulment) {
            return $this->foundationsOf($subDecision->target);
        }

        $foundation = $this->foundationOf($subDecision);

        return null === $foundation
            ? []
            : [$foundation];
    }

    /**
     * @return list<Foundation>
     */
    private function foundationsOf(LedgerDecision $decision): array
    {
        $foundations = [];
        foreach ($decision->getSubdecisions() as $subDecision) {
            if ($subDecision instanceof Annulment) {
                $foundations = [
                    ...$foundations,
                    ...$this->foundationsOf($subDecision->target),
                ];
                continue;
            }

            $foundation = $this->foundationOf($subDecision);
            if (null === $foundation) {
                continue;
            }

            $foundations[] = $foundation;
        }

        return $foundations;
    }

    private function foundationOf(SubDecision $subDecision): ?Foundation
    {
        return match (true) {
            $subDecision instanceof Foundation => $subDecision,
            $subDecision instanceof FoundationReference => $subDecision->foundation,
            $subDecision instanceof Discharge => $subDecision->installation->foundation,
            default => null,
        };
    }

    /**
     * The projection's form of a foundation hash. The ledger and the projection render the same
     * composite key differently (space-separated vs hyphenated), and the resolver looks bodies up
     * by the projection's form, so the dispatcher must match it exactly.
     */
    private function projectionHash(Foundation $foundation): string
    {
        return DecisionFoundation::hashFor(
            $foundation->getMeetingType()->value,
            $foundation->getMeetingNumber(),
            $foundation->getDecisionPoint(),
            $foundation->getDecisionNumber(),
            $foundation->sequence,
        );
    }
}

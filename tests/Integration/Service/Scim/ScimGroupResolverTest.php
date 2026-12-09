<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Database\Enums\MembershipTypes;
use App\Entity\Decision\AssociationYear;
use App\Entity\Decision\BoardMember;
use App\Entity\Decision\Keyholder;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Repository\Decision\BoardMemberRepository;
use App\Repository\Decision\KeyholderRepository;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganMemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function range;

/**
 * The resolver turns a group source key into the name, identifier and membership the projection
 * has. The board and status groups are the newest kinds, so each is pinned against the seed.
 */
final class ScimGroupResolverTest extends DatabaseTestCase
{
    public function testItResolvesTheCurrentBoardGroupToTheServingBoard(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::BOARD_CURRENT,
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Current',
            $group->displayName,
        );
        self::assertSame(
            'board:current',
            $group->externalId,
        );

        // The group has the members the register counts as on the board today: a released board
        // leaves it on its release date, not at the later discharge.
        $expected = array_values(array_map(
            static fn (BoardMember $boardMember): int => $boardMember->member->lidnr,
            array_filter(
                self::getContainer()->get(BoardMemberRepository::class)->findAll(),
                static fn (BoardMember $boardMember): bool => $boardMember->member->isCurrentBoard($boardMember),
            ),
        ));
        self::assertEqualsCanonicalizing(
            $expected,
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheRecentBoardsGroupAsTheUnionOfSixYears(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::BOARD_RECENT,
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Boards',
            $group->displayName,
        );

        self::assertEqualsCanonicalizing(
            $this->unionOfBoardYears(AssociationYear::fromDate(new DateTimeImmutable())->getYear()),
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheGraduatesStatusGroup(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::STATUS_GRADUATES,
            );

        self::assertNotNull($group);
        self::assertSame(
            'GRADUATES',
            $group->displayName,
        );
        self::assertSame(
            self::getContainer()->get(MemberRepository::class)->findActiveLidnrsByType(MembershipTypes::Graduate),
            $group->memberLidnrs,
        );
    }

    public function testItResolvesABoardFunctionGroupToTheServingMember(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                'function:Secretaris',
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Secretary',
            $group->displayName,
        );
        self::assertSame(
            'board:secretary',
            $group->externalId,
        );
        // The current board's secretary, the second seat of the current term.
        self::assertSame(
            [MemberPopulationFixture::BOARD + 1],
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheReleasedButUndischargedGroup(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                'function:Secretaris:plus',
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_SecretaryPlus',
            $group->displayName,
        );
        self::assertSame(
            'board:secretary:plus',
            $group->externalId,
        );
        // The seed's previous board is released but not discharged; its secretary, the second
        // seat of that term, is in the Plus group rather than the current one.
        self::assertSame(
            [8055],
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheKeyholdersStatusGroupToTheCurrentGrants(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::STATUS_KEYHOLDERS,
            );

        self::assertNotNull($group);
        self::assertSame(
            'KEYHOLDERS',
            $group->displayName,
        );
        self::assertSame(
            'STATUS:keyholders',
            $group->externalId,
        );

        // The seed grants one current key and withdraws the other; the group has the member of
        // the grant that is still valid.
        $currentLidnrs = array_values(array_map(
            static fn (Keyholder $keyholder): int => $keyholder->member->lidnr,
            array_filter(
                self::getContainer()->get(KeyholderRepository::class)->findAll(),
                static fn (Keyholder $keyholder): bool => $keyholder->isCurrent(),
            ),
        ));
        self::assertEqualsCanonicalizing(
            $currentLidnrs,
            $group->memberLidnrs,
        );
    }

    public function testItResolvesABodyFunctionGroupToTheCurrentOfficeholders(): void
    {
        $chair = null;
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $organMember) {
            if (
                InstallationFunctions::Chair === $organMember->function
                && $organMember->isCurrent()
            ) {
                $chair = $organMember;

                break;
            }
        }

        self::assertNotNull(
            $chair,
            'The seed must have a current chair.',
        );
        $hash = $chair->organ->foundation->getHash();
        $group = self::getContainer()->get(ScimGroupResolver::class)->resolve(
            ScimGroupResolver::bodyFunctionKey(
                $hash,
                InstallationFunctions::Chair,
            ),
        );

        self::assertNotNull($group);
        self::assertSame(
            'BODY_' . $chair->organ->abbr . '_Chair',
            $group->displayName,
        );
        self::assertSame(
            'BODY:' . $hash . ':' . InstallationFunctions::Chair->value,
            $group->externalId,
        );
        self::assertContains(
            $chair->member->lidnr,
            $group->memberLidnrs,
        );
    }

    public function testAnAbrogatedBodyHasNoFunctionGroups(): void
    {
        $organ = null;
        foreach (self::getContainer()->get(OrganRepository::class)->findAbrogated() as $candidate) {
            $hasFunction = false;
            foreach (
                self::getContainer()->get(OrganMemberRepository::class)->findFunctionsByOrgan(
                    (int) $candidate->id,
                ) as $function
            ) {
                if ($function->isAdministrative()) {
                    continue;
                }

                $hasFunction = true;
                break;
            }

            if ($hasFunction) {
                $organ = $candidate;

                break;
            }
        }

        self::assertNotNull(
            $organ,
            'The seed must have an abrogated body with installations.',
        );

        $resolver = self::getContainer()->get(ScimGroupResolver::class);
        $hash = $organ->foundation->getHash();

        // The body itself still resolves: its membership is frozen at the abrogation date.
        self::assertNotNull(
            $resolver->resolve(
                $hash,
            ),
        );

        $chairKey = ScimGroupResolver::bodyFunctionKey(
            $hash,
            InstallationFunctions::Chair,
        );
        self::assertNotContains(
            $chairKey,
            $resolver->refsForBody(
                $hash,
            ),
            'An abrogated body owns no function groups.',
        );
        self::assertNull(
            $resolver->resolve(
                $chairKey,
            ),
        );
        self::assertNotContains(
            $chairKey,
            $resolver->allSourceKeys(),
        );
    }

    public function testTheInactiveFraternityGroupIsSeparateFromTheActiveBody(): void
    {
        $inactive = null;
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $organMember) {
            if (
                InstallationFunctions::InactiveMember === $organMember->function
                && $organMember->isCurrent()
            ) {
                $inactive = $organMember;

                break;
            }
        }

        self::assertNotNull(
            $inactive,
            'The seed must have a current inactive fraternity member.',
        );
        $hash = $inactive->organ->foundation->getHash();
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $active = $resolver->resolve(
            $hash,
        );
        self::assertNotNull($active);
        self::assertNotContains(
            $inactive->member->lidnr,
            $active->memberLidnrs,
        );

        $inactiveGroup = $resolver->resolve(
            $hash . ScimGroupResolver::BODY_INACTIVE_SUFFIX,
        );
        self::assertNotNull($inactiveGroup);
        self::assertSame(
            'BODY_' . $inactive->organ->abbr . '_Inactive',
            $inactiveGroup->displayName,
        );
        self::assertContains(
            $inactive->member->lidnr,
            $inactiveGroup->memberLidnrs,
        );
    }

    public function testGroupForFillsTheSourceLinkOfEachKind(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $board = $resolver->groupFor(
            ScimGroupResolver::BOARD_CURRENT,
            'BOARD_Current',
        );
        self::assertNotNull($board);
        self::assertTrue($board->derived);
        self::assertSame(
            ScimGroupResolver::BOARD_CURRENT,
            $board->boardMarker,
        );
        self::assertNull($board->organ);
        self::assertNull($board->boardYear);
        self::assertNull($board->status);

        $year = $resolver->groupFor(
            '44',
            'BOARD_44',
        );
        self::assertNotNull($year);
        self::assertSame(
            2025,
            $year->boardYear,
        );
        self::assertNull($year->boardMarker);

        $status = $resolver->groupFor(
            ScimGroupResolver::STATUS_KEYHOLDERS,
            'KEYHOLDERS',
        );
        self::assertNotNull($status);
        self::assertSame(
            ScimGroupStatus::Keyholders,
            $status->status,
        );
        self::assertNull($status->organ);

        $inactive = null;
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $organMember) {
            if (
                InstallationFunctions::InactiveMember === $organMember->function
                && $organMember->isCurrent()
            ) {
                $inactive = $organMember;

                break;
            }
        }

        self::assertNotNull(
            $inactive,
            'The seed must have a current inactive fraternity member.',
        );
        $inactiveGroup = $resolver->groupFor(
            $inactive->organ->foundation->getHash() . ScimGroupResolver::BODY_INACTIVE_SUFFIX,
            'BODY_X_Inactive',
        );
        self::assertNotNull($inactiveGroup);
        self::assertTrue($inactiveGroup->inactiveSeat);
        self::assertSame(
            $inactive->organ->foundation->getHash(),
            $inactiveGroup->organ?->foundation->getHash(),
        );
        self::assertNull($inactiveGroup->organFunction);

        $function = $resolver->groupFor(
            ScimGroupResolver::bodyFunctionKey(
                $inactive->organ->foundation->getHash(),
                InstallationFunctions::Chair,
            ),
            'BODY_X_Chair',
        );
        self::assertNotNull($function);
        self::assertSame(
            InstallationFunctions::Chair,
            $function->organFunction,
        );
        self::assertNotNull($function->organ);
    }

    public function testACustomKeyIsNeitherResolvableNorLinkable(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        self::assertNull($resolver->resolve('GROUP:17'));
        self::assertNull($resolver->groupFor('GROUP:17', 'Study group'));
    }

    public function testTheEnumerationsCoverTheGroupsTheSyncProduces(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $all = $resolver->allSourceKeys();
        foreach (
            [
                ScimGroupResolver::BOARD_CURRENT,
                ScimGroupResolver::BOARD_RECENT,
                ScimGroupResolver::STATUS_MEMBERS,
                ScimGroupResolver::STATUS_GRADUATES,
                ScimGroupResolver::STATUS_KEYHOLDERS,
            ] as $expected
        ) {
            self::assertContains(
                $expected,
                $all,
            );
        }

        foreach (ScimGroupStatus::cases() as $status) {
            self::assertContains(
                $status->value,
                $all,
            );
        }

        $bodyKeys = $resolver->refsForBody(
            $this->aBodyHash(),
        );
        foreach ($resolver->associationWideSourceKeys() as $key) {
            self::assertNotContains(
                $key,
                $bodyKeys,
                'An association-wide group is not a body group.',
            );
        }
    }

    /**
     * A body hash the seed resolves, for the enumeration tests.
     */
    private function aBodyHash(): string
    {
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $organMember) {
            if (InstallationFunctions::Chair === $organMember->function) {
                return $organMember->organ->foundation->getHash();
            }
        }

        self::markTestSkipped('The seed must have a body.');
    }

    /**
     * @return list<int>
     */
    private function unionOfBoardYears(int $currentFirstYear): array
    {
        $repo = self::getContainer()->get(BoardMemberRepository::class);
        $memberLidnrs = [];
        foreach (
            range(
                $currentFirstYear - 5,
                $currentFirstYear,
            ) as $firstYear
        ) {
            $memberLidnrs = [
                ...$memberLidnrs,
                ...$repo->findMembersOfAssociationYear($firstYear),
            ];
        }

        return array_values(array_unique($memberLidnrs));
    }
}

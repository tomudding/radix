<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security\User;

use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Decision\Organ;
use App\Entity\Decision\OrganMember;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Decision\OrganMemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Security\User\ScimGroupVoter;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

use function in_array;
use function sprintf;

/**
 * The body's keyholders (the chair and the secretary) and the administrators manage the body's
 * custom SCIM groups. A member can be installed in several functions of one body, so the vote
 * scans every installation of the body rather than stopping at the first; a member of one body
 * has no vote over another.
 */
final class ScimGroupVoterTest extends DatabaseTestCase
{
    public function testAnAdminMayManageAnyBody(): void
    {
        $this->authenticate(8000);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $this->anOrgan(),
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $this->aCustomGroup(),
            ),
        );
    }

    public function testTheChairOfABodyMayManageItsGroups(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $chair->organ,
            ),
        );

        $group = $this->aCustomGroup();
        $group->organ = $chair->organ;
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $group,
            ),
        );
    }

    public function testTheSecretaryOfABodyMayManageItsGroups(): void
    {
        $secretary = $this->aCurrentInstallation(
            InstallationFunctions::Secretary,
        );
        $this->authenticate($secretary->member->lidnr);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $secretary->organ,
            ),
        );
    }

    public function testAKeyholderOfOneBodyHasNoVoteOverAnother(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        foreach (self::getContainer()->get(OrganRepository::class)->findAll() as $organ) {
            if ($organ->id === $chair->organ->id) {
                continue;
            }

            $isKeyholderHere = false;
            foreach ($chair->member->getCurrentOrganInstallations() as $installation) {
                if (
                    $installation->organ->id === $organ->id
                    && in_array(
                        $installation->function,
                        [
                            InstallationFunctions::Chair,
                            InstallationFunctions::Secretary,
                        ],
                        true,
                    )
                ) {
                    $isKeyholderHere = true;

                    break;
                }
            }

            if ($isKeyholderHere) {
                continue;
            }

            self::assertFalse(
                $this->checker()->isGranted(
                    ScimGroupVoter::MANAGE,
                    $organ,
                ),
                sprintf(
                    'Body %d is not the chair\'s body.',
                    $organ->id,
                ),
            );

            return;
        }

        self::markTestSkipped('The seed must have more than one body.');
    }

    public function testAnOrdinaryMemberOfABodyMayNotManageItsGroups(): void
    {
        $ordinary = $this->anOrdinaryInstallation();
        $this->authenticate($ordinary->member->lidnr);

        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $ordinary->organ,
            ),
        );
    }

    private function checker(): AuthorizationCheckerInterface
    {
        return self::getContainer()->get(AuthorizationCheckerInterface::class);
    }

    private function authenticate(int $lidnr): void
    {
        $account = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $account,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $account,
            'main',
            8000 === $lidnr ? ['ROLE_ADMIN'] : $account->getRoles(),
        ));
    }

    private function anOrgan(): Organ
    {
        $organ = self::getContainer()->get(OrganRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Organ::class,
            $organ,
        );

        return $organ;
    }

    private function aCustomGroup(): Group
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
            organ: $this->anOrgan(),
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $this->entityManager->flush();

        return $group;
    }

    private function aCurrentInstallation(InstallationFunctions $function): OrganMember
    {
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $installation) {
            if (
                $function === $installation->function
                && $installation->isCurrent()
            ) {
                return $installation;
            }
        }

        self::markTestSkipped(
            sprintf(
                'The seed must have a current %s.',
                $function->name,
            ),
        );
    }

    /**
     * A current installation in a body where the member is neither chair nor secretary: the
     * member may view the body's derived groups but not manage its custom groups.
     */
    private function anOrdinaryInstallation(): OrganMember
    {
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $installation) {
            if (
                !$installation->isCurrent()
                || in_array(
                    $installation->function,
                    [
                        InstallationFunctions::Chair,
                        InstallationFunctions::Secretary,
                        InstallationFunctions::InactiveMember,
                    ],
                    true,
                )
            ) {
                continue;
            }

            $isKeyholderHere = false;
            foreach ($installation->member->getCurrentOrganInstallations() as $other) {
                if (
                    $other->organ->id === $installation->organ->id
                    && in_array(
                        $other->function,
                        [
                            InstallationFunctions::Chair,
                            InstallationFunctions::Secretary,
                        ],
                        true,
                    )
                ) {
                    $isKeyholderHere = true;

                    break;
                }
            }

            if (!$isKeyholderHere) {
                return $installation;
            }
        }

        self::markTestSkipped('The seed must have an ordinary body member.');
    }
}

<?php

declare(strict_types=1);

namespace App\Security\User;

use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Decision\Organ;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Entity\User\User;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Authorizes managing the custom SCIM groups of a body: its keyholders (the chair and the
 * secretary, the members the body's key is granted to) and the administrators. A derived group
 * is taken from the register and read-only for everyone, so the vote never reaches it: the
 * administration refuses before asking.
 *
 * @extends Voter<string, Group|Organ>
 */
final class ScimGroupVoter extends Voter
{
    public const string MANAGE = 'SCIM_GROUP_MANAGE';

    public function __construct(
        private readonly Security $security,
    ) {
    }

    #[Override]
    protected function supports(
        string $attribute,
        mixed $subject,
    ): bool {
        return self::MANAGE === $attribute
            && ($subject instanceof Group || $subject instanceof Organ);
    }

    #[Override]
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        if ($this->security->isGranted(UserRoles::Admin->value)) {
            return true;
        }

        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $organ = $subject instanceof Group
            ? $subject->organ
            : $subject;
        if (null === $organ) {
            return false;
        }

        // A member can be installed in several functions of one body (an ordinary membership
        // beside the chair's), so every installation of the body is scanned, not only the first.
        $organId = $organ->id;
        $mayManage = false;
        foreach ($user->member->getCurrentOrganInstallations() as $installation) {
            if ($installation->organ->id !== $organId) {
                continue;
            }

            $mayManage = $mayManage
                || InstallationFunctions::Chair === $installation->function
                || InstallationFunctions::Secretary === $installation->function;
        }

        return $mayManage;
    }
}

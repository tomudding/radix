<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Decision\Organ;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Form\Database\MemberLookupType;
use App\Form\User\ScimCustomGroupType;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Security\User\ScimGroupVoter;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\ViewModel\Scim\ScimBodyGroupRow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function count;

/**
 * The custom SCIM groups of a body: the body's derived groups listed read-only (their
 * membership comes from the register, and there is nothing to manage) and the custom groups
 * fully managed, with their membership. The body's keyholders (chair and secretary) and the
 * administrators manage; every other member only views. An abrogated body takes no new
 * custom groups: its groups are the membership frozen at the abrogation, and no one adds more.
 *
 * The page only dispatches; the handlers do the work on the SCIM transport, so a save returns
 * before the source has answered. Deleting a custom group leaves its object on the source in
 * place: a SCIM DELETE removes the underlying Authentik object, and the nightly reconciliation
 * reports the orphan rather than deleting it.
 */
#[IsGranted(
    attribute: UserRoles::ActiveMember->value,
    message: 'You are not allowed to manage SCIM groups.',
)]
#[Route(path: '/admin/scim-sync')]
class ScimGroupController extends AbstractController
{
    public function __construct(
        private readonly OrganRepository $organRepository,
        private readonly GroupRepository $groupRepository,
        private readonly MemberRepository $memberRepository,
        private readonly ScimGroupResolver $groupResolver,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/bodies',
        name: 'admin/scim-sync/groups',
        methods: ['GET'],
    )]
    public function index(): Response
    {
        return $this->render(
            'user/admin/scim-groups.html.twig',
            [
                'organs' => $this->organRepository->findAllForSyncSelect(),
            ],
        );
    }

    #[Route(
        path: '/bodies/{organ}/groups',
        name: 'admin/scim-sync/groups/body',
        requirements: [
            'organ' => '\d+',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function body(
        Request $request,
        Organ $organ,
    ): Response {
        $mayManage = $this->isGranted(
            ScimGroupVoter::MANAGE,
            $organ,
        );

        $form = null;
        // An abrogated body takes no new custom groups, for anyone: its groups are the
        // membership frozen at the abrogation.
        if (
            $mayManage
            && null === $organ->abrogationDate
        ) {
            $group = new Group(
                displayName: '',
                derived: false,
                organ: $organ,
            );
            $form = $this->createForm(
                ScimCustomGroupType::class,
                $group,
            );
            $form->handleRequest($request);

            if (
                $form->isSubmitted()
                && $form->isValid()
            ) {
                // The created name carries the body's prefix, like the body's derived groups.
                $group->displayName = ScimGroupKey::customDisplayName(
                    $organ->abbr,
                    $group->displayName,
                );

                $this->entityManager->persist($group);
                $this->entityManager->flush();

                // The group's key is its own id under the sync's scheme, and only known once
                // the row has an id.
                $group->sourceKey = ScimGroupKey::customExternalId(
                    (int) $group->id,
                );
                $this->entityManager->flush();

                $this->messageBus->dispatch(new SyncGroupMessage(
                    $group->sourceKey,
                ));

                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans('The group has been created.'),
                );

                return $this->redirectToRoute(
                    'admin/scim-sync/groups/body',
                    [
                        'organ' => $organ->id,
                    ],
                );
            }
        }

        return $this->render(
            'user/admin/scim-group-body.html.twig',
            [
                'organ' => $organ,
                'form' => $form,
                'mayManage' => $mayManage,
                'derivedGroups' => $this->derivedGroups(
                    $organ,
                ),
                'customGroups' => $this->groupRepository->findCustomByOrgan($organ),
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/edit',
        name: 'admin/scim-sync/groups/edit',
        requirements: [
            'group' => '\d+',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        Group $group,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);

        $form = $this->createForm(
            ScimCustomGroupType::class,
            $group,
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $this->entityManager->flush();

            $this->messageBus->dispatch(new SyncGroupMessage(
                (string) $group->sourceKey,
            ));

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The group has been saved.'),
            );

            return $this->redirectToRoute(
                'admin/scim-sync/groups/edit',
                [
                    'group' => $group->id,
                ],
            );
        }

        $memberForm = $this->createForm(MemberLookupType::class);

        return $this->render(
            'user/admin/scim-group-edit.html.twig',
            [
                'group' => $group,
                'form' => $form,
                'memberForm' => $memberForm,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/members',
        name: 'admin/scim-sync/groups/member-add',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_member_add-" ~ args["group"].id',
        ),
        tokenKey: '_csrf_token',
    )]
    public function addMember(
        Request $request,
        Group $group,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);

        $form = $this->createForm(MemberLookupType::class);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            // The picker resolves the register's member; the group's membership is the
            // projection's, which contains every member the register has.
            $picked = $form->getData();
            $member = null !== $picked
                ? $this->memberRepository->findSimple(
                    $picked->lidnr,
                )
                : null;

            if (null === $member) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans('There is no member with that membership number.'),
                );
            } elseif ($group->isMember($member->lidnr)) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans(
                        '%name% is already a member of the group.',
                        [
                            '%name%' => $member->getFullName(),
                        ],
                    ),
                );
            } else {
                $group->addMember($member);
                $this->entityManager->flush();

                $this->messageBus->dispatch(new SyncGroupMessage(
                    (string) $group->sourceKey,
                ));

                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans(
                        '%name% has been added to the group.',
                        [
                            '%name%' => $member->getFullName(),
                        ],
                    ),
                );
            }
        } else {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('The member could not be added.'),
            );
        }

        return $this->redirectToRoute(
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/members/{lidnr}/remove',
        name: 'admin/scim-sync/groups/member-remove',
        requirements: [
            'group' => '\d+',
            'lidnr' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_member_remove-" ~ args["group"].id ~ "-" ~ args["lidnr"]',
        ),
        tokenKey: '_csrf_token',
    )]
    public function removeMember(
        Group $group,
        int $lidnr,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);

        $member = $this->memberRepository->findSimple($lidnr);
        if (
            null !== $member
            && $group->isMember($lidnr)
        ) {
            $group->removeMember($member);
            $this->entityManager->flush();

            $this->messageBus->dispatch(new SyncGroupMessage(
                (string) $group->sourceKey,
            ));

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans(
                    '%name% has been removed from the group.',
                    [
                        '%name%' => $member->getFullName(),
                    ],
                ),
            );
        }

        return $this->redirectToRoute(
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/delete',
        name: 'admin/scim-sync/groups/delete',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_delete-" ~ args["group"].id',
        ),
        tokenKey: '_csrf_token',
    )]
    public function delete(Group $group): Response
    {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);

        $organ = $group->organ;

        // Deleting the group also deletes its membership rows. The object on the source is
        // left in place: the nightly reconciliation reports it as an orphan rather than
        // deleting it.
        $this->entityManager->remove($group);
        $this->entityManager->flush();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans(
                'The group has been deleted; the SCIM source keeps its object, '
                . 'and the reconciliation reports it.',
            ),
        );

        return null !== $organ
            ? $this->redirectToRoute(
                'admin/scim-sync/groups/body',
                [
                    'organ' => $organ->id,
                ],
            )
            : $this->redirectToRoute('admin/scim-sync/groups');
    }

    /**
     * The body's derived groups, resolved from the register on every render: the name and the
     * member count come from the resolver, and the SCIM state from the row, null until the
     * first push.
     *
     * @return list<ScimBodyGroupRow>
     */
    private function derivedGroups(Organ $organ): array
    {
        $sourceKeys = $this->groupResolver->refsForBody(
            $organ->foundation->getHash(),
        );

        $rows = [];
        foreach (
            $this->groupRepository->findBy(
                [
                    'sourceKey' => $sourceKeys,
                ],
            ) as $group
        ) {
            $rows[(string) $group->sourceKey] = $group;
        }

        $groups = [];
        foreach ($sourceKeys as $sourceKey) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                continue;
            }

            $groups[] = new ScimBodyGroupRow(
                displayName: $resolved->displayName,
                memberCount: count($resolved->memberLidnrs),
                scimSyncedAt: ($rows[$sourceKey] ?? null)?->scimSyncedAt,
            );
        }

        return $groups;
    }

    private function assertCustom(Group $group): void
    {
        if ($group->derived) {
            throw $this->createAccessDeniedException(
                'Groups derived from the register cannot be edited.',
            );
        }
    }
}

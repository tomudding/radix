<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ScimGroupController;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Database\Enums\InstallationFunctions;
use App\Entity\Decision\Organ;
use App\Entity\Decision\OrganMember;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganMemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_values;

/**
 * The body's groups page and the custom groups on it: the derived groups listed read-only, the
 * custom groups created, renamed, given members and deleted, and the sync dispatched for every change.
 *
 * The actions are invoked directly with the current user set on the token storage, as the sync
 * page's test does: the HTTP boundary itself is left to the browser-level suite.
 */
final class ScimGroupControllerTest extends DatabaseTestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private MessageBusInterface $bus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = [];
        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });
    }

    public function testTheIndexListsTheBodies(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        $response = $this->controller()->index();

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Bodies',
            (string) $response->getContent(),
        );
    }

    public function testTheBodyPageListsTheDerivedGroupsAndTheCustomGroups(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $organ = $this->anOrgan();

        $response = $this->controller()->body(
            $this->aRequest(),
            $organ,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Derived groups',
            (string) $response->getContent(),
        );
        self::assertStringContainsString(
            'Custom groups',
            (string) $response->getContent(),
        );
    }

    public function testAKeyholderCreatesACustomGroupAndTheSyncIsDispatched(): void
    {
        $keyholder = $this->aKeyholder();
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/scim-sync/bodies/' . $keyholder->organ->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study group',
            ],
        );
        $session = $request->getSession();

        $response = $this->controller()->body(
            $request,
            $keyholder->organ,
        );

        $this->assertRedirected($response);

        $groups = self::getContainer()->get(GroupRepository::class)->findCustomByOrgan(
            $keyholder->organ,
        );
        self::assertCount(
            1,
            $groups,
        );
        $group = $groups[0];
        self::assertSame(
            'BODY_' . $keyholder->organ->abbr . '_STUDY GROUP',
            $group->displayName,
        );
        self::assertFalse($group->derived);
        self::assertSame(
            'GROUP:' . $group->id,
            $group->sourceKey,
        );

        self::assertEquals(
            [
                new SyncGroupMessage(
                    'GROUP:' . $group->id,
                ),
            ],
            $this->dispatched,
        );
        self::assertContains(
            'The group has been created.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnAbrogatedBodyTakesNoNewCustomGroups(): void
    {
        $organs = self::getContainer()->get(OrganRepository::class)->findAbrogated();
        self::assertNotEmpty(
            $organs,
            'The seed must have an abrogated body.',
        );
        $organ = $organs[0];

        // An administrator passes the voter; the abrogation is what refuses the group.
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        $request = $this->postFormRequest(
            '/admin/scim-sync/bodies/' . $organ->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study group',
            ],
        );

        $response = $this->controller()->body(
            $request,
            $organ,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertSame(
            [],
            self::getContainer()->get(GroupRepository::class)->findCustomByOrgan(
                $organ,
            ),
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAKeyholderRenamesACustomGroupAndTheSyncIsDispatched(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->organ);
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/scim-sync/groups/' . $group->id . '/edit',
            'scim_custom_group',
            [
                'displayName' => 'Renamed group',
            ],
        );

        $response = $this->controller()->edit(
            $request,
            $group,
        );

        $this->assertRedirected($response);
        self::assertSame(
            'Renamed group',
            self::getContainer()->get(GroupRepository::class)->find($group->id)?->displayName,
        );
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testAMemberIsAddedToAndRemovedFromACustomGroup(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->organ);
        $this->authenticate($keyholder->member->lidnr);

        $member = self::getContainer()->get(MemberRepository::class)->findAll()[1];
        self::assertNotNull($member);

        $addRequest = $this->postFormRequest(
            '/admin/scim-sync/groups/' . $group->id . '/members',
            'member_lookup',
            [
                'name' => $member->getFullName(),
                'lidnr' => (string) $member->lidnr,
            ],
        );

        $this->controller()->addMember(
            $addRequest,
            $group,
        );

        self::assertTrue($group->isMember($member->lidnr));
        self::assertCount(
            1,
            $this->dispatched,
        );

        $this->dispatched = [];
        $this->controller()->removeMember(
            $group,
            $member->lidnr,
        );

        self::assertFalse($group->isMember($member->lidnr));
        self::assertCount(
            1,
            $this->dispatched,
        );
    }

    public function testDeletingACustomGroupLeavesTheSourceObjectToTheReconciliation(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->organ);
        $this->authenticate($keyholder->member->lidnr);
        $this->pushRequestWithSession();

        $groupId = $group->id;
        $this->controller()->delete($group);

        self::assertNull(
            self::getContainer()->get(GroupRepository::class)->find($groupId),
        );
        // Nothing is dispatched: a SCIM DELETE removes the underlying Authentik object, and the
        // reconciliation reports the orphan rather than deleting it.
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    private function controller(): ScimGroupController
    {
        $container = self::getContainer();

        $controller = new ScimGroupController(
            $container->get(OrganRepository::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $container->get(ScimGroupResolver::class),
            $this->bus,
            $this->entityManager,
            $container->get(TranslatorInterface::class),
        );
        $controller->setContainer($container);

        return $controller;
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

    /**
     * A current organ installation whose member is the body's chair: the keyholder who manages
     * the body's custom groups.
     */
    private function aKeyholder(): OrganMember
    {
        foreach (self::getContainer()->get(OrganMemberRepository::class)->findAll() as $installation) {
            if (
                InstallationFunctions::Chair === $installation->function
                && $installation->isCurrent()
            ) {
                return $installation;
            }
        }

        self::fail('The seed must have a current body chair.');
    }

    private function aCustomGroup(Organ $organ): Group
    {
        $group = new Group(
            displayName: 'Study group',
            derived: false,
            organ: $organ,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $this->entityManager->flush();

        return $group;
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

    private function aRequest(): Request
    {
        return new Request();
    }

    /**
     * A POST carrying a submitted form: the form's name is its type's block prefix, the CSRF
     * field is `_csrf_token` and its value is the stateless token the forms of this app carry.
     *
     * The request is pushed on the request stack with its session: the CSRF manager validates
     * against the request on the stack, and a same-origin browser sends the fetch metadata with
     * the submission.
     *
     * @param array<string, string> $fields
     */
    private function postFormRequest(
        string $uri,
        string $formName,
        array $fields,
    ): Request {
        $csrf = self::getContainer()->get('security.csrf.token_manager');
        self::assertInstanceOf(
            CsrfTokenManagerInterface::class,
            $csrf,
        );

        $session = self::getContainer()->get('session.factory')->createSession();
        $request = Request::create(
            $uri,
            'POST',
            [
                $formName => [
                    ...$fields,
                    '_csrf_token' => $csrf->getToken('submit')->getValue(),
                ],
            ],
        );
        $request->setSession($session);
        $request->headers->set(
            'Sec-Fetch-Site',
            'same-origin',
        );
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    private function pushRequestWithSession(): FlashBagAwareSessionInterface
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        return $session;
    }

    /**
     * @return list<string>
     */
    private function flash(
        SessionInterface $session,
        string $type,
    ): array {
        return array_values(
            self::flashBag($session)->get($type),
        );
    }

    private function assertRedirected(Response $response): void
    {
        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
    }
}

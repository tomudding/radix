<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ScimSyncController;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\User;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Decision\MemberRepository;
use App\Repository\Decision\OrganRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function array_values;

/**
 * The sync page is thin glue over the dispatcher; these pin what each button dispatches, the
 * flash it sets, and that a disabled sync dispatches nothing and answers every id the same way,
 * so a member number or foundation hash is never confirmed while the feature is off.
 *
 * The actions are invoked directly with the current user set on the token storage, rather than
 * over HTTP: the app's session guard force-logs-out any session not backed by a managed-session
 * row, so a synthetic browser session never survives a request. The HTTP boundary itself
 * (routing, the access rule, sudo, CSRF) is left to the browser-level suite, where a real login
 * establishes a real managed session.
 */
final class ScimSyncControllerTest extends DatabaseTestCase
{
    private MessageBusInterface $bus;

    /** @var list<object> */
    private array $dispatched = [];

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

    public function testThePageRendersTheSyncState(): void
    {
        $this->authenticate();
        $this->pushRequestWithSession();

        $response = $this->controller()->index();

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
    }

    public function testTheFullSyncDispatchesEveryMemberAndGroup(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $response = $this->controller()->syncAll();

        $this->assertRedirected($response);
        self::assertNotEmpty(
            array_filter(
                $this->dispatched,
                static fn (object $message): bool => $message instanceof SyncUserMessage,
            ),
        );
        self::assertNotEmpty(
            array_filter(
                $this->dispatched,
                static fn (object $message): bool => $message instanceof SyncGroupMessage,
            ),
        );
        self::assertContains(
            'The full sync has been dispatched to the worker queue.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testOneMemberSyncDispatchesThatMemberOnly(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'lidnr',
            8000,
        );

        $response = $this->controller()->syncUser($request);

        $this->assertRedirected($response);
        self::assertSame(
            [8000],
            array_values(array_map(
                static fn (SyncUserMessage $message): int => $message->getLidnr(),
                array_filter(
                    $this->dispatched,
                    static fn (object $message): bool => $message instanceof SyncUserMessage,
                ),
            )),
        );
        self::assertContains(
            'The account of member 8000 has been dispatched to the worker queue.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnUnknownMemberIsReportedAndNothingIsDispatched(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'lidnr',
            999999,
        );

        $response = $this->controller()->syncUser($request);

        $this->assertRedirected($response);
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertContains(
            'No member with membership number 999999.',
            $this->flash(
                $session,
                AlertTypes::Danger->value,
            ),
        );
    }

    public function testOneBodySyncDispatchesTheGroupsOfThatBody(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $hash = $this->aBodyHash();
        $request = new Request();
        $request->request->set(
            'body',
            $hash,
        );

        $response = $this->controller()->syncBody($request);

        $this->assertRedirected($response);
        self::assertNotEmpty($this->dispatched);
        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncGroupMessage::class,
                $message,
            );
        }

        self::assertContains(
            'The body has been dispatched to the worker queue.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnUnknownBodyIsReportedAndNothingIsDispatched(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'body',
            'BV-99999.99999.99999.99999',
        );

        $response = $this->controller()->syncBody($request);

        $this->assertRedirected($response);
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertContains(
            'That body does not exist.',
            $this->flash(
                $session,
                AlertTypes::Danger->value,
            ),
        );
    }

    public function testADisabledSyncRefusesWithoutConfirmingAnyId(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $controller = $this->controller(scimEnabled: false);

        $controller->syncAll();

        $memberRequest = new Request();
        $memberRequest->request->set(
            'lidnr',
            999999,
        );
        $controller->syncUser($memberRequest);

        $bodyRequest = new Request();
        $bodyRequest->request->set(
            'body',
            'BV-99999.99999.99999.99999',
        );
        $controller->syncBody($bodyRequest);

        self::assertSame(
            [],
            $this->dispatched,
        );

        // Every refusal answers the same way: an unknown member number or foundation hash is
        // never confirmed while the feature is off.
        $flashes = self::flashBag($session)->get(
            AlertTypes::Danger->value,
        );
        self::assertCount(
            3,
            $flashes,
        );
        foreach ($flashes as $flash) {
            self::assertStringContainsString(
                'SCIM sync is disabled',
                $flash,
            );
        }
    }

    private function controller(bool $scimEnabled = true): ScimSyncController
    {
        $container = self::getContainer();
        $memberRepository = $container->get(MemberRepository::class);

        $controller = new ScimSyncController(
            new ScimSyncDispatcher(
                $this->bus,
                $memberRepository,
                $container->get(GroupRepository::class),
                $container->get(ScimGroupResolver::class),
                $scimEnabled,
            ),
            $container->get(ScimSyncStatusProvider::class),
            $memberRepository,
            $container->get(OrganRepository::class),
            $container->get(TranslatorInterface::class),
            $scimEnabled,
        );
        $controller->setContainer($container);

        return $controller;
    }

    private function aBodyHash(): string
    {
        foreach (
            self::getContainer()->get(OrganRepository::class)->findAllForSyncSelect() as $organ
        ) {
            return $organ->foundation->getHash();
        }

        self::fail('The seed projection holds no body.');
    }

    private function authenticate(): void
    {
        $user = $this->entityManager->getRepository(User::class)->find(8000);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_ADMIN'],
        ));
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
        FlashBagAwareSessionInterface $session,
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
        self::assertStringContainsString(
            '/admin/scim-sync',
            $response->getTargetUrl(),
        );
    }
}

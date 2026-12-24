<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\ExpiredLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginHookFailed;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Error\Infrastructure\Http\PresentedApiFailure;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Throwable;
use Twig\Error\RuntimeError;

/**
 * A page whose call to identity is refused, as it is once the access token expired, against StubIdentityApi.
 */
#[CoversClass(RestartLoginOnRefusedToken::class)]
final class RestartLoginOnRefusedTokenTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;
    private TokenStorage $tokenStorage;

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken(new PostAuthenticationToken(new WebUser(self::PRINCIPAL_ID, 'Alice Example'), 'main', ['ROLE_USER']));
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        CapturedLog::clear();
    }

    public function testARefusedTokenEndsTheSessionAndStartsANewLoginAtTheSamePage(): void
    {
        self::signIn($this->browser);
        $this->browser->disableReboot();
        $sessionId = $this->browser->getRequest()->getSession()->getId();
        self::assertNotNull($this->tokenStore()->load($sessionId));
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(
            401,
            ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401, 'detail' => 'The access token is not valid.'],
            ['WWW-Authenticate' => 'Bearer error="invalid_token"'],
        ));

        $this->browser->request('GET', self::APP . '/?page=2');

        self::assertResponseRedirects(self::APP . '/?page=2');
        self::assertNull($this->tokenStore()->load($sessionId));
        self::assertNull($this->signedInUser());
        self::assertNotSame($sessionId, $this->browser->getRequest()->getSession()->getId());
        $notices = array_filter(CapturedLog::messages('notice'), static fn(string $message): bool => str_starts_with($message, 'A service API refused'));
        self::assertCount(1, $notices);

        $this->browser->followRedirect();
        self::authorizationRequest($this->browser->getResponse());
    }

    public function testATokenRefusedAgainRightAfterTheNewLoginIsLeftToTheErrorHandling(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]));
        $this->browser->request('GET', self::APP . '/');
        self::assertResponseRedirects(self::APP . '/');
        $this->browser->followRedirect();
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));
        self::assertResponseRedirects(self::APP . '/');

        $this->browser->followRedirect();

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertCount(1, array_filter(CapturedLog::messages(), static fn(string $message): bool => str_starts_with($message, 'A service API refused')));
    }

    /**
     * @return iterable<string, array{MockResponse, int, string, class-string<Throwable>}>
     */
    public static function otherFailures(): iterable
    {
        yield 'no user record' => [StubIdentityApi::problem(404, ['type' => 'user-not-found', 'title' => 'User not found', 'status' => 404]), Response::HTTP_NOT_FOUND, 'warning', ApiNotFound::class];
        yield 'a 500 problem' => [StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]), Response::HTTP_BAD_GATEWAY, 'critical', ApiServerError::class];
        yield 'a timeout' => [new MockResponse((static function (): iterable {
            yield '';
        })()), Response::HTTP_GATEWAY_TIMEOUT, 'critical', ApiTransportFailed::class];
    }

    /**
     * @param class-string<Throwable> $class
     */
    #[DataProvider('otherFailures')]
    public function testAnyOtherFailureIsLeftToTheErrorHandlingAndKeepsTheLogin(MockResponse $answer, int $status, string $level, string $class): void
    {
        self::signIn($this->browser);
        $this->browser->disableReboot();
        $sessionId = $this->browser->getRequest()->getSession()->getId();
        StubIdentityApi::answer('GET', StubIdentityApi::ME, $answer);

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame($status);
        self::assertInstanceOf(WebUser::class, $this->signedInUser());
        self::assertNotNull($this->tokenStore()->load($sessionId));
        $failures = array_values(array_filter(CapturedLog::records(), static fn(array $record): bool => $level === ($record['level'] ?? null)));
        self::assertCount(1, $failures);
        $context = $failures[0]['context'] ?? null;
        self::assertIsArray($context);
        self::assertIsArray($context['exception'] ?? null);
        self::assertSame(PresentedApiFailure::class, $context['exception']['class'] ?? null);
        self::assertIsArray($context['exception']['previous'] ?? null);
        self::assertSame($class, $context['exception']['previous']['class'] ?? null);
    }

    public function testAnotherMethodThanGetGoesToTheLandingPage(): void
    {
        $event = $this->event(Request::create('https://app.test/gardens', 'POST'), self::refused());

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/', $response->getTargetUrl());
        self::assertNull($this->tokenStorage->getToken());
    }

    public function testARefusalWrappedByATemplateRestartsTheLoginAndMarksTheRestart(): void
    {
        $request = Request::create('https://app.test/gardens?page=2');
        $event = $this->event($request, new RuntimeError('An exception has been thrown during the rendering of a template.', previous: self::refused()));

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://app.test/gardens?page=2', $response->getTargetUrl());
        self::assertEqualsWithDelta(time(), $request->getSession()->get(ExpiredLogin::RESTARTED_AT), 2);
    }

    public function testARefusalAfterTheIntervalSinceTheLastRestartRestartsAgain(): void
    {
        $request = Request::create('https://app.test/');
        $event = $this->event($request, self::refused());
        $request->getSession()->set(ExpiredLogin::RESTARTED_AT, time() - ExpiredLogin::RESTART_INTERVAL);

        $this->listener()($event);

        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
    }

    public function testARefusalWithinTheIntervalSinceTheLastRestartIsLeftToTheErrorHandling(): void
    {
        $request = Request::create('https://app.test/');
        $event = $this->event($request, self::refused());
        $request->getSession()->set(ExpiredLogin::RESTARTED_AT, time() - ExpiredLogin::RESTART_INTERVAL + 5);

        $this->listener()($event);

        self::assertNull($event->getResponse());
        self::assertNotNull($this->tokenStorage->getToken());
    }

    public function testARefusalWithoutASignedInUserIsLeftToTheErrorHandling(): void
    {
        $this->tokenStorage->setToken(null);
        $event = $this->event(Request::create('https://app.test/'), self::refused());

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @return iterable<string, array{Throwable, int}>
     */
    public static function leftAlone(): iterable
    {
        yield 'another problem' => [ApiProblemException::of('GET', 'https://api.test/v1/me', new Problem(404, 'user-not-found', 'User not found')), HttpKernelInterface::MAIN_REQUEST];
        yield 'a failed login hook that was refused' => [new LoginHookFailed(self::refused()), HttpKernelInterface::MAIN_REQUEST];
        yield 'a failed login hook wrapped again' => [new RuntimeException('wrapped', previous: new LoginHookFailed(self::refused())), HttpKernelInterface::MAIN_REQUEST];
        yield 'another exception' => [new RuntimeException('other'), HttpKernelInterface::MAIN_REQUEST];
        yield 'a refused token in a sub-request' => [self::refused(), HttpKernelInterface::SUB_REQUEST];
    }

    #[DataProvider('leftAlone')]
    public function testLeavesEverythingElseAlone(Throwable $exception, int $type): void
    {
        $event = $this->event(Request::create('https://app.test/'), $exception, $type);

        $this->listener()($event);

        self::assertNull($event->getResponse());
        self::assertNotNull($this->tokenStorage->getToken());
    }

    private static function refused(): ApiProblemException
    {
        return ApiProblemException::of('GET', 'https://api.test/v1/me', new Problem(401, 'unauthenticated', 'Unauthenticated'));
    }

    private function listener(): RestartLoginOnRefusedToken
    {
        $urls = self::createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/');
        $store = new TokenStore(Valkey::connect(), random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600);

        return new RestartLoginOnRefusedToken($store, $this->tokenStorage, $urls, new NullLogger());
    }

    private function event(Request $request, Throwable $exception, int $type = HttpKernelInterface::MAIN_REQUEST): ExceptionEvent
    {
        $request->setSession(new Session(new MockArraySessionStorage()));

        return new ExceptionEvent(self::createStub(HttpKernelInterface::class), $request, $type, $exception);
    }

    private function signedInUser(): mixed
    {
        $tokenStorage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);

        return $tokenStorage->getToken()?->getUser();
    }

    private function tokenStore(): TokenStore
    {
        $store = self::getContainer()->get(TokenStore::class);
        self::assertInstanceOf(TokenStore::class, $store);

        return $store;
    }
}

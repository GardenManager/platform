<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\LoginHookFailed;
use GardenManager\Web\Authentication\Infrastructure\Security\StartSessionOnLogin;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\RecordingLogger;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

/**
 * The login hook at the callback of oidc_login: a login stands only when identity answered it.
 */
#[CoversClass(StartSessionOnLogin::class)]
#[CoversClass(LoginHookFailed::class)]
final class StartSessionOnLoginTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        RecordingLogger::clear();
    }

    public function testALoginCallsTheHookOnceWithoutABody(): void
    {
        self::signIn($this->browser);

        $hooks = array_values(array_filter(StubIdentityApi::requests(), static fn(array $request): bool => StubIdentityApi::SESSION === $request['url']));
        self::assertCount(1, $hooks);
        self::assertSame('POST', $hooks[0]['method']);
        self::assertSame('', $hooks[0]['body']);
        self::assertNotNull($this->signedInUser());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failedHooks(): iterable
    {
        yield 'a 500 problem' => [StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500])];
        yield 'a refused token' => [StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], ['WWW-Authenticate' => 'Bearer error="invalid_token"'])];
        yield 'a service principal' => [StubIdentityApi::problem(403, ['type' => 'not-a-user', 'title' => 'Not a user', 'status' => 403])];
        yield 'a 502 of the proxy' => [new MockResponse('Bad Gateway', ['http_code' => 502])];
        yield 'a timeout' => [new MockResponse((static function (): iterable {
            yield '';
        })())];
    }

    #[DataProvider('failedHooks')]
    public function testAFailedHookUndoesTheLoginAndDeletesItsTokens(MockResponse $answer): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::SESSION, $answer);
        $this->browser->disableReboot();
        $this->browser->request('GET', self::APP . '/');

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertNull($this->signedInUser());
        $session = $this->browser->getRequest()->getSession();
        self::assertNull($this->tokenStore()->load($session->getId()));
        $payload = serialize($session->all());
        foreach (StubOidcProvider::lastIssued() as $kind => $value) {
            self::assertStringNotContainsString($value, $payload, $kind . ' in the session');
        }
        self::assertStringNotContainsString(self::PRINCIPAL_ID, $payload);
        self::assertSame(LoginHookFailed::class, $this->uncaughtException()::class);

        $this->browser->request('GET', self::APP . '/');
        self::authorizationRequest($this->browser->getResponse());
    }

    private function uncaughtException(): Throwable
    {
        foreach (RecordingLogger::records() as $record) {
            $exception = $record['context']['exception'] ?? null;
            if ('critical' === $record['level'] && $exception instanceof Throwable) {
                return $exception;
            }
        }
        self::fail('No uncaught exception was logged.');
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

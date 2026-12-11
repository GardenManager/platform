<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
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
 * A page whose call to identity is refused, as it is once the access token expired, against StubIdentityApi.
 */
#[CoversClass(RestartLoginOnRefusedToken::class)]
final class RestartLoginOnRefusedTokenTest extends WebTestCase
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
        $notices = array_filter(
            RecordingLogger::records(),
            static fn(array $record): bool => 'notice' === $record['level'] && str_starts_with($record['message'], 'A service API refused'),
        );
        self::assertCount(1, $notices);

        $this->browser->followRedirect();
        self::authorizationRequest($this->browser->getResponse());
    }

    /**
     * @return iterable<string, array{MockResponse, class-string<Throwable>}>
     */
    public static function otherFailures(): iterable
    {
        yield 'no user record' => [StubIdentityApi::problem(404, ['type' => 'user-not-found', 'title' => 'User not found', 'status' => 404]), ApiNotFound::class];
        yield 'a 500 problem' => [StubIdentityApi::problem(500, ['type' => 'internal-server-error', 'title' => 'Internal Server Error', 'status' => 500]), ApiServerError::class];
        yield 'a timeout' => [new MockResponse((static function (): iterable {
            yield '';
        })()), ApiTransportFailed::class];
    }

    /**
     * @param class-string<Throwable> $class
     */
    #[DataProvider('otherFailures')]
    public function testAnyOtherFailureIsLeftToTheErrorHandlingAndKeepsTheLogin(MockResponse $answer, string $class): void
    {
        self::signIn($this->browser);
        $this->browser->disableReboot();
        $sessionId = $this->browser->getRequest()->getSession()->getId();
        StubIdentityApi::answer('GET', StubIdentityApi::ME, $answer);

        $this->browser->request('GET', self::APP . '/');

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertInstanceOf(WebUser::class, $this->signedInUser());
        self::assertNotNull($this->tokenStore()->load($sessionId));
        $uncaught = array_filter(array_map(
            static fn(array $record): mixed => 'critical' === $record['level'] ? $record['context']['exception'] ?? null : null,
            RecordingLogger::records(),
        ), static fn(mixed $exception): bool => $exception instanceof Throwable);
        self::assertSame([$class], array_values(array_map(get_class(...), $uncaught)));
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

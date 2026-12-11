<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginHookFailed;
use GardenManager\Web\Authentication\Infrastructure\Security\RestartLoginOnRefusedToken;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Redis;
use RuntimeException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Throwable;

#[CoversClass(RestartLoginOnRefusedToken::class)]
final class RestartLoginOnRefusedTokenTest extends TestCase
{
    private TokenStorage $tokenStorage;
    private RestartLoginOnRefusedToken $listener;

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken(new PostAuthenticationToken(new WebUser('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example'), 'main', ['ROLE_USER']));
        $urls = self::createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/');
        $this->listener = new RestartLoginOnRefusedToken(new TokenStore(new Redis(), random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600), $this->tokenStorage, $urls, new NullLogger());
    }

    public function testAnotherMethodThanGetGoesToTheLandingPage(): void
    {
        $event = $this->event(Request::create('https://app.test/gardens', 'POST'), self::refused());

        ($this->listener)($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/', $response->getTargetUrl());
        self::assertNull($this->tokenStorage->getToken());
    }

    /**
     * @return iterable<string, array{Throwable, int}>
     */
    public static function leftAlone(): iterable
    {
        yield 'another problem' => [ApiProblemException::of('GET', 'https://api.test/v1/me', new Problem(404, 'user-not-found', 'User not found')), HttpKernelInterface::MAIN_REQUEST];
        yield 'a failed login hook that was refused' => [new LoginHookFailed(self::refused()), HttpKernelInterface::MAIN_REQUEST];
        yield 'another exception' => [new RuntimeException('other'), HttpKernelInterface::MAIN_REQUEST];
        yield 'a refused token in a sub-request' => [self::refused(), HttpKernelInterface::SUB_REQUEST];
    }

    #[DataProvider('leftAlone')]
    public function testLeavesEverythingElseAlone(Throwable $exception, int $type): void
    {
        $event = $this->event(Request::create('https://app.test/'), $exception, $type);

        ($this->listener)($event);

        self::assertNull($event->getResponse());
        self::assertNotNull($this->tokenStorage->getToken());
    }

    private static function refused(): ApiProblemException
    {
        return ApiProblemException::of('GET', 'https://api.test/v1/me', new Problem(401, 'unauthenticated', 'Unauthenticated'));
    }

    private function event(Request $request, Throwable $exception, int $type = HttpKernelInterface::MAIN_REQUEST): ExceptionEvent
    {
        $request->setSession(new Session(new MockArraySessionStorage()));

        return new ExceptionEvent(self::createStub(HttpKernelInterface::class), $request, $type, $exception);
    }
}

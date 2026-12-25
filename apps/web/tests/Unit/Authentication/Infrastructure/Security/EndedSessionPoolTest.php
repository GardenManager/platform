<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\EndedSessionPool;
use GardenManager\Web\Authentication\Infrastructure\Security\ForgetEndedSessionOnLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Oidc\OidcEndedSessions;

#[CoversClass(EndedSessionPool::class)]
#[CoversClass(ForgetEndedSessionOnLogin::class)]
final class EndedSessionPoolTest extends TestCase
{
    private const string SID = 'the-session';

    public function testAnEndThatIsNotStoredFailsTheRequestOfTheProvider(): void
    {
        $sessions = new OidcEndedSessions(new EndedSessionPool($this->fullPool()), 'main', 60);

        $this->expectException(RuntimeException::class);

        $sessions->record(self::SID);
    }

    public function testALoginForgetsTheEndOfItsSessionOnly(): void
    {
        $pool = new EndedSessionPool(new ArrayAdapter());
        $sessions = new OidcEndedSessions($pool, 'main', 60);
        $sessions->record(self::SID);
        $sessions->record('another-session');
        $event = $this->login($storage = new TokenStorage());

        new ForgetEndedSessionOnLogin($pool, $storage)($event);

        self::assertFalse($sessions->has(self::SID));
        self::assertTrue($sessions->has('another-session'));
        self::assertNotNull($storage->getToken());
    }

    public function testALoginWhoseEndedSessionIsNotForgottenFails(): void
    {
        $event = $this->login($storage = new TokenStorage());

        $forget = new ForgetEndedSessionOnLogin(new EndedSessionPool($this->fullPool()), $storage);

        $this->expectException(RuntimeException::class);
        try {
            $forget($event);
        } finally {
            self::assertNull($storage->getToken());
        }
    }

    private function fullPool(): CacheItemPoolInterface
    {
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn(new CacheItem());
        $pool->method('save')->willReturn(false);

        return $pool;
    }

    private function login(TokenStorage $storage): LoginSuccessEvent
    {
        $user = new WebUser('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        $token = new PostAuthenticationToken($user, 'main', ['ROLE_USER']);
        $token->setAttribute('oidc_sid', self::SID);
        $storage->setToken($token);

        return new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            new SelfValidatingPassport(new UserBadge($user->principalId, static fn(): WebUser => $user)),
            $token,
            new Request(),
            null,
            'main',
        );
    }
}

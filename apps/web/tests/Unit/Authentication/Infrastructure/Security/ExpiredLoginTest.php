<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\ExpiredLogin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

#[CoversClass(ExpiredLogin::class)]
final class ExpiredLoginTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testTheIntervalBeginsAgainWithTheLoginHoweverLongTheUserTook(): void
    {
        ExpiredLogin::mark($this->session);
        $this->session->set(ExpiredLogin::RESTARTED_AT, time() - 10 * ExpiredLogin::RESTART_INTERVAL);
        self::assertFalse(ExpiredLogin::restartedRecently($this->session));

        $this->logIn();

        self::assertTrue(ExpiredLogin::restartedRecently($this->session));
        self::assertCount(1, $this->session->getFlashBag()->peek('info'));
    }

    public function testALoginThatFollowedNoExpiredSessionIsNotMarked(): void
    {
        $this->logIn();

        self::assertFalse(ExpiredLogin::restartedRecently($this->session));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    private function logIn(): void
    {
        $request = Request::create('https://app.test/oidc/callback');
        $request->setSession($this->session);
        $event = self::createStub(LoginSuccessEvent::class);
        $event->method('getRequest')->willReturn($request);

        new ExpiredLogin()->tellUser($event);
    }
}

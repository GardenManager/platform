<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\SessionLoginReturn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(SessionLoginReturn::class)]
final class SessionLoginReturnTest extends TestCase
{
    public function testAPageThatWasAskedForIsToldOnceByItsPathAndQuery(): void
    {
        $request = self::request();
        SessionLoginReturn::request($request->getSession(), 'https://app.gm.localtest.me/?sort=name');
        $returns = new SessionLoginReturn();

        self::assertTrue($returns->wasRequested($request, '/?sort=name'));
        self::assertFalse($returns->wasRequested($request, '/?sort=name'), 'asking forgets it');
    }

    public function testAnotherPageOrAForgottenOneWasNotAskedFor(): void
    {
        $request = self::request();
        $returns = new SessionLoginReturn();

        SessionLoginReturn::request($request->getSession(), '/t/01JF3Q7X8Y9Z0A1B2C3D4E5F6G');
        self::assertFalse($returns->wasRequested($request, 'https://app.gm.localtest.me/'));
        SessionLoginReturn::request($request->getSession(), '/');
        SessionLoginReturn::forget($request->getSession());
        self::assertFalse($returns->wasRequested($request, '/'));
        self::assertFalse($returns->wasRequested(new Request(), '/'), 'a request without a session');
    }

    private static function request(): Request
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}

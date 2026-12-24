<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Throwable;

/**
 * A fetched request whose session store fails: reading it again while the failure is handled would hide the failure
 * from the error handling.
 */
#[CoversClass(LoginEntryPoint::class)]
final class LoginEntryPointTest extends TestCase
{
    private int $reads = 0;

    public function testAFailureThatAsksForNoLoginLeavesTheSessionAlone(): void
    {
        $this->remember(new RuntimeException('The session store does not answer.'));

        self::assertSame(0, $this->reads);
    }

    public function testADeniedRequestReadsTheSessionAlsoWhenTheDenialIsWrapped(): void
    {
        $this->expectExceptionMessageIsOrContains('The session store does not answer.');

        $this->remember(new RuntimeException('wrapped', previous: new AccessDeniedException()));
    }

    private function remember(Throwable $failure): void
    {
        $request = Request::create('https://app.test/', cookies: ['__Host-gm_session' => 'a1'], server: ['HTTP_TURBO_FRAME' => 'home-landing']);
        $session = self::createStub(SessionInterface::class);
        $session->method('getName')->willReturnCallback(function (): never {
            ++$this->reads;

            throw new RuntimeException('The session store does not answer.');
        });
        $request->setSession($session);

        new LoginEntryPoint(self::createStub(AuthenticationEntryPointInterface::class))
            ->rememberTargetPath(new ExceptionEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $failure));
    }
}

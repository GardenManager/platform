<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Lets a new login forget the logout before it, so that an expired session signs in again as usual.
 */
#[AsEventListener]
final readonly class ForgetLogoutOnLogin
{
    public function __invoke(LoginSuccessEvent $event): void
    {
        $response = $event->getResponse();
        if (null !== $response && $event->getRequest()->cookies->has(SignedOut::COOKIE)) {
            SignedOut::forgetIn($response);
        }
    }
}

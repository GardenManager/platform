<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Leaves the session cookie of the browser alone in a 401 with the marker of LoginEntryPoint. Several requests of a page
 * may get one, and the last may arrive after /login set the cookie of the session that holds the state of the login.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class KeepSessionCookie
{
    /** After the session listener of the framework (-1000), which sets and clears the cookie. */
    public const int PRIORITY = -1008;

    public function __invoke(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        if (!$headers->has(LoginEntryPoint::MARKER) || !$event->getRequest()->hasSession()) {
            return;
        }
        $session = $event->getRequest()->getSession()->getName();
        foreach ($headers->getCookies() as $cookie) {
            if ($session === $cookie->getName()) {
                $headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}

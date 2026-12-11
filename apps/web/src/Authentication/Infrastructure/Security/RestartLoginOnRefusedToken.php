<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Exception\ApiUnauthenticated;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * When a service API refuses the access token of the session, as it does once the token expired, ends the login
 * and the session with its tokens, and redirects to the page again, which starts a new login. A GET or HEAD goes
 * back to its own URL, any other method to the landing page.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class RestartLoginOnRefusedToken
{
    /** Before the firewall and the error handling of the framework. */
    public const int PRIORITY = 16;

    public function __construct(
        private TokenStore $store,
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof ApiUnauthenticated || !$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $this->tokenStorage->setToken(null);
        if ($request->hasSession()) {
            $session = $request->getSession();
            if ('' !== $session->getId()) {
                $this->store->delete($session->getId());
            }
            $session->invalidate();
        }
        $this->logger->notice('A service API refused the access token of the session; the login starts again: {message}', ['message' => $exception->getMessage()]);

        $event->setResponse(new RedirectResponse($request->isMethod('GET') || $request->isMethod('HEAD')
            ? $request->getUri()
            : $this->urls->generate('home_landing')));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Exception\ApiUnauthenticated;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\LoginExpired;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

/**
 * When a service API refuses the access token of a signed-in user, or the session gets no other one without a new login
 * (LoginExpired), ends the login and the session with its tokens, and redirects to the page again, which starts a new
 * login that returns there, as a page that was asked for. A GET or HEAD goes back to its own URL, any other method to
 * the landing page. A request that Turbo or a Live Component fetches gets the 401 of LoginEntryPoint instead, with which
 * the page signs in again.
 *
 * The refusal may be wrapped, as Twig wraps an exception of a template, but not in LoginHookFailed. It is left to
 * the error handling without a signed-in user, and shortly after the last restart of the session (ExpiredLogin), when
 * the token of the new login is refused too.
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
        $refusal = self::refusal($event->getThrowable());
        $request = $event->getRequest();
        if (null === $refusal || !$event->isMainRequest() || null === $this->tokenStorage->getToken() || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        if (ExpiredLogin::restartedRecently($session)) {
            return;
        }

        $this->tokenStorage->setToken(null);
        if ('' !== $session->getId()) {
            $this->store->delete($session->getId());
        }
        $session->invalidate();
        $this->logger->notice($refusal instanceof LoginExpired
            ? 'The tokens of the session cannot be refreshed; the login starts again: {message}'
            : 'A service API refused the access token of the session; the login starts again: {message}', ['message' => $refusal->getMessage()]);

        if (TurboRequest::isFetched($request)) {
            $event->setResponse(LoginEntryPoint::loginRequired());

            return;
        }
        ExpiredLogin::mark($session);
        $page = $request->isMethod('GET') || $request->isMethod('HEAD') ? $request->getUri() : $this->urls->generate('home_landing');
        SessionLoginReturn::request($session, $page);
        $event->setResponse(new RedirectResponse($page));
    }

    private static function refusal(Throwable $exception): ApiUnauthenticated|LoginExpired|null
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof LoginHookFailed) {
                return null;
            }
            if ($current instanceof ApiUnauthenticated || $current instanceof LoginExpired) {
                return $current;
            }
        }

        return null;
    }
}

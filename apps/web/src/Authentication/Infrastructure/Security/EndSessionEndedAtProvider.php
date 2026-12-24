<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\Exception\OidcSessionEndedException;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Ends the session of web with its tokens at the first request after a back-channel logout of the provider, when the
 * firewall refuses the login of a remembered `sid`. For the user the login expired: a page starts a new one that returns
 * there, and a fetched request gets the 401 of LoginEntryPoint.
 *
 * After the response, or before the new login that a callback completes, it reports the logout to identity with the
 * access token of the ended login, unless that expired, and RevokeTokensAfterLogout revokes the refresh token. Neither
 * failure keeps the session, and of several requests at once only the one that took the tokens does either.
 */
final class EndSessionEndedAtProvider implements ResetInterface
{
    /** Before RevokeTokensAfterLogout, since a provider may end the access token with the refresh token. */
    public const int BEFORE_REVOCATION = 16;

    private ?string $accessToken = null;

    public function __construct(
        private readonly TokenStore $store,
        private readonly RevokeTokensAfterLogout $revocation,
        private readonly IdentityApi $identity,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    #[AsEventListener]
    public function endSession(TokenDeauthenticatedEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->getException() instanceof OidcSessionEndedException || !$request->hasSession()) {
            return;
        }
        $tokens = $this->store->take($request->getSession()->getId());
        $this->restartSession($request);
        if (null === $tokens) {
            return;
        }

        $expired = null !== $tokens->accessTokenExpiresAt && $this->clock->now()->getTimestamp() >= $tokens->accessTokenExpiresAt;
        $this->accessToken = $expired ? null : $tokens->accessToken;
        $this->logger->notice($expired
            ? 'The provider ended the session of {principal}; the access token expired, so the audit log does not hold the logout.'
            : 'The provider ended the session of {principal}.', ['principal' => $event->getOriginalToken()->getUserIdentifier()]);
        if (null !== $tokens->refreshToken) {
            $this->revocation->schedule($tokens->refreshToken);
        }
        if (CountFailedCallbacks::isCallback($request)) {
            // identity records the new login within this request, and the logout comes before it.
            $this->report();
        }
    }

    #[AsEventListener(priority: self::BEFORE_REVOCATION)]
    public function reportAfterResponse(TerminateEvent $event): void
    {
        $this->report();
    }

    public function reset(): void
    {
        $this->accessToken = null;
    }

    #[HandlesApiFailures(reason: 'The session has ended; the logout stands without its entry in the audit log.')]
    private function report(): void
    {
        $accessToken = $this->accessToken;
        $this->accessToken = null;
        if (null === $accessToken) {
            return;
        }
        try {
            $this->identity->endSessionOf($accessToken);
        } catch (Throwable $exception) {
            $this->logger->warning('identity did not record the logout: {message}', ['message' => $exception->getMessage()]);
        }
    }

    private function restartSession(Request $request): void
    {
        // The session holds the state of the login that ends with this request, and the login gives it a new id.
        if (CountFailedCallbacks::isCallback($request)) {
            return;
        }
        $session = $request->getSession();
        $session->invalidate();
        if (!TurboRequest::isFetched($request)) {
            ExpiredLogin::mark($session);
            // Without the query, which may hold a secret, such as the token of an invitation.
            $page = $request->getBaseUrl() . $request->getPathInfo();
            SessionLoginReturn::request($session, $request->isMethodSafe() ? $page : $this->urls->generate('home_landing'));
        }
    }
}

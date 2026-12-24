<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Throwable;

/**
 * RP-initiated logout: reports the logout to identity, then leads the browser to the end-session endpoint that discovery
 * announces, with the ID token of the token store, and from there to the signed-out page. Without such an endpoint, or
 * without tokens, the browser goes to the signed-out page at once. The tokens are deleted and the firewall ends the
 * session of web after this listener, whatever failed at identity or at the provider.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class EndSessionOnLogout
{
    /** Before the listeners of the firewall, which choose a target of their own (64) and end the session (0). */
    public const int PRIORITY = 128;

    /** The attribute in which the CSRF check leaves what it stores in the session after the response. */
    private const string CSRF_STRATEGY = 'csrf-token';

    public function __construct(
        private IdentityApi $identity,
        private TokenStore $store,
        private RevokeTokensAfterLogout $revocation,
        #[Autowire(service: 'security.authenticator.oidc_login.discovery.' . LoginEntryPoint::FIREWALL)]
        private OidcDiscovery $discovery,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(LogoutEvent $event): void
    {
        $request = $event->getRequest();
        $tokens = null === $event->getToken() ? null : $this->takeTokens($request);
        // Either would act on the session that ends here: the one keeps a new session, the other needs its tokens.
        $request->attributes->remove(self::CSRF_STRATEGY);
        $request->attributes->remove(SessionTokens::REFRESHED);

        $atProvider = null === $tokens ? null : $this->endSessionRequest($tokens->idToken);
        // Without a login, a logout under way in another tab keeps its state, with which the provider leads back.
        $signedOut = (null === $event->getToken() ? SignedOut::of($request) : null) ?? SignedOut::now(null !== $atProvider);
        $response = new RedirectResponse(null === $atProvider
            ? $this->urls->generate('authentication_signed_out', ['state' => $signedOut->state])
            : $atProvider . '&state=' . $signedOut->state, RedirectResponse::HTTP_SEE_OTHER);
        $signedOut->rememberIn($response);
        $event->setResponse($response);

        if (null !== $tokens?->refreshToken) {
            $this->revocation->schedule($tokens->refreshToken);
        }
    }

    /**
     * Tells identity, which may refresh the tokens, and takes the latest ones out of the store; a refused refresh leaves
     * none there, but the ID token of the earlier ones still names the session at the provider.
     */
    #[HandlesApiFailures(reason: 'The logout stands without its entry in the audit log.')]
    private function takeTokens(Request $request): ?OidcTokens
    {
        $sessionId = $request->getSession()->getId();
        $before = $this->store->load($sessionId);
        try {
            $this->identity->endSession();
        } catch (Throwable $exception) {
            $this->logger->warning('identity did not record the logout: {message}', ['message' => $exception->getMessage()]);
        }

        $tokens = $this->store->load($sessionId) ?? $before;
        $this->store->delete($sessionId);

        return $tokens;
    }

    /**
     * The URL of the end-session request without its state, or null when discovery gives no endpoint.
     */
    private function endSessionRequest(#[SensitiveParameter] string $idToken): ?string
    {
        try {
            $endpoint = $this->discovery->getSecureEndpoint('end_session_endpoint');
        } catch (AuthenticationException) {
            $this->logger->warning('Discovery gives no end-session endpoint, so the logout ends the session of web only.');

            return null;
        }

        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => $this->urls->generate('authentication_signed_out', referenceType: UrlGeneratorInterface::ABSOLUTE_URL),
        ], '', '&', PHP_QUERY_RFC3986);
    }
}

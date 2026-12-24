<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;
use UnexpectedValueException;

/**
 * Moves the tokens of an oidc_login from the security token, which the session keeps, to the token store, under the
 * new session id that the session strategy gives at login. When they cannot be stored it empties the token storage,
 * which leaves the session without a login, and lets the exception through.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class StoreTokensOnLogin
{
    /** Below the SessionStrategyListener, at 0. */
    public const int PRIORITY = -16;

    /** The attributes in which oidc_login leaves the tokens on the security token. */
    private const array TOKEN_ATTRIBUTES = ['oauth2_access_token', 'oidc_id_token', 'oauth2_refresh_token', 'oauth2_access_token_expires_at'];

    public function __construct(
        private TokenStore $store,
        private TokenStorageInterface $tokenStorage,
        private ClockInterface $clock,
    ) {}

    #[HandlesApiFailures(reason: 'Undoes the login when the tokens cannot be stored, for any reason, and throws the failure again.')]
    public function __invoke(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        $attributes = $token->getAttributes();
        $tokens = array_intersect_key($attributes, array_flip(self::TOKEN_ATTRIBUTES));
        if ([] === $tokens) {
            return;
        }
        $token->setAttributes(array_diff_key($attributes, $tokens));

        try {
            $accessToken = $tokens['oauth2_access_token'] ?? null;
            $idToken = $tokens['oidc_id_token'] ?? null;
            if (!is_string($accessToken) || !is_string($idToken)) {
                throw new UnexpectedValueException('The login carries no access token or no ID token.');
            }
            $refreshToken = $tokens['oauth2_refresh_token'] ?? null;
            $expiresAt = $tokens['oauth2_access_token_expires_at'] ?? null;

            $this->store->save($event->getRequest()->getSession()->getId(), new OidcTokens(
                $accessToken,
                $idToken,
                is_string($refreshToken) && '' !== $refreshToken ? $refreshToken : null,
                is_int($expiresAt) ? $expiresAt : null,
                $this->clock->now()->getTimestamp(),
            ));
        } catch (Throwable $exception) {
            $this->tokenStorage->setToken(null);

            throw $exception;
        }
    }
}

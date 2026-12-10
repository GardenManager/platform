<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Moves the tokens of an oidc_login from the security token, which the session keeps, to the token store, under the
 * new session id that the session strategy gives at login.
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
    ) {}

    public function __invoke(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        $attributes = $token->getAttributes();
        $accessToken = $attributes['oauth2_access_token'] ?? null;
        $idToken = $attributes['oidc_id_token'] ?? null;
        if (!is_string($accessToken) || !is_string($idToken)) {
            return;
        }
        $refreshToken = $attributes['oauth2_refresh_token'] ?? null;
        $expiresAt = $attributes['oauth2_access_token_expires_at'] ?? null;

        $this->store->save($event->getRequest()->getSession()->getId(), new OidcTokens(
            $accessToken,
            $idToken,
            is_string($refreshToken) ? $refreshToken : null,
            is_int($expiresAt) ? $expiresAt : null,
        ));
        $token->setAttributes(array_diff_key($attributes, array_flip(self::TOKEN_ATTRIBUTES)));
    }
}

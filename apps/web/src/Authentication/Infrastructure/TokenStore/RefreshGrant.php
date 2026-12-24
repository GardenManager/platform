<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcTokenRefresher;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Exchanges a refresh token at the token endpoint that discovery announces, through a refresher of Symfony on
 * RefreshClient, which also validates a new ID token against the earlier one. It takes no lock and stores nothing.
 *
 * Neither exception it throws has a previous one: the message of an HTTP exception may quote the answer of the provider.
 */
final readonly class RefreshGrant
{
    /**
     * @param OidcTokenRefresher $refresher of the firewall of web, on RefreshClient
     */
    public function __construct(
        private OidcTokenRefresher $refresher,
    ) {}

    /**
     * @throws LoginExpired       when the provider refuses the refresh or answers with tokens that are not valid
     * @throws RefreshUnavailable when the provider does not answer the request or cannot right now
     */
    public function refresh(OidcTokens $tokens): OidcTokens
    {
        $token = new PostAuthenticationToken(new InMemoryUser('refresh', null), LoginEntryPoint::FIREWALL, []);
        $token->setAttributes([
            'oauth2_access_token' => $tokens->accessToken,
            'oidc_id_token' => $tokens->idToken,
            'oauth2_refresh_token' => $tokens->refreshToken,
        ]);

        try {
            $this->refresher->refresh($token);
        } catch (AuthenticationException $exception) {
            throw self::isHttpFailure($exception)
                ? RefreshUnavailable::provider('its keys cannot be read.')
                : LoginExpired::refused($exception->getMessage());
        }

        return new OidcTokens(
            self::text($token->getAttribute('oauth2_access_token')),
            self::text($token->getAttribute('oidc_id_token')),
            self::text($token->getAttribute('oauth2_refresh_token')),
            is_int($expiresAt = $token->getAttribute('oauth2_access_token_expires_at')) ? $expiresAt : null,
            $tokens->loggedInAt,
        );
    }

    private static function isHttpFailure(Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ExceptionInterface) {
                return true;
            }
        }

        return false;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedValueException('The refresh left no token.');
    }
}

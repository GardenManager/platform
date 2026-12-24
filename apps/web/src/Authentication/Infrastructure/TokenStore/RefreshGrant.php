<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcTokenRefresher;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Exchanges a refresh token at the token endpoint that discovery announces, through the refresher of oidc_login, which
 * also validates a new ID token against the earlier one. It takes no lock and stores nothing.
 *
 * Neither exception it throws has a previous one: the message of an HTTP exception may quote the answer of the provider.
 */
final readonly class RefreshGrant
{
    /** The answers of 400 to 499 that ask for another attempt. */
    private const array RETRYABLE = [408, 429];

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.token_refresher.' . LoginEntryPoint::FIREWALL)]
        private OidcTokenRefresher $refresher,
        #[Autowire(service: 'security.authenticator.oidc_login.discovery.' . LoginEntryPoint::FIREWALL)]
        private OidcDiscovery $discovery,
    ) {}

    /**
     * @throws LoginExpired       when the provider refuses the refresh token or answers with tokens that are not valid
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
            $tokenEndpoint = $this->discovery->getSecureEndpoint('token_endpoint');
        } catch (AuthenticationException $exception) {
            throw RefreshUnavailable::provider(self::reason(self::httpFailure($exception), 'the discovery document cannot be used'));
        }

        try {
            $this->refresher->refresh($token);
        } catch (AuthenticationException $exception) {
            $failure = self::httpFailure($exception);
            if (null !== $failure && !self::isRefusal($failure, $tokenEndpoint)) {
                throw RefreshUnavailable::provider(self::reason($failure));
            }

            throw LoginExpired::refused(self::reason($failure, $exception->getMessage()));
        }

        return new OidcTokens(
            self::text($token->getAttribute('oauth2_access_token')),
            self::text($token->getAttribute('oidc_id_token')),
            self::text($token->getAttribute('oauth2_refresh_token')),
            is_int($expiresAt = $token->getAttribute('oauth2_access_token_expires_at')) ? $expiresAt : null,
            $tokens->loggedInAt,
        );
    }

    /**
     * Whether the token endpoint refused the request for good. A failed request for the signing keys is none: the
     * provider accepted the refresh token before.
     */
    private static function isRefusal(ExceptionInterface $failure, string $tokenEndpoint): bool
    {
        if (!$failure instanceof HttpExceptionInterface || $tokenEndpoint !== $failure->getResponse()->getInfo('url')) {
            return false;
        }
        $status = $failure->getResponse()->getStatusCode();

        return $status >= 400 && $status < 500 && !in_array($status, self::RETRYABLE, true);
    }

    private static function httpFailure(Throwable $exception): ?ExceptionInterface
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ExceptionInterface) {
                return $current;
            }
        }

        return null;
    }

    private static function reason(?ExceptionInterface $failure, string $otherwise = ''): string
    {
        return match (true) {
            null === $failure => $otherwise,
            $failure instanceof HttpExceptionInterface => sprintf('it answered with status %d.', $failure->getResponse()->getStatusCode()),
            default => $failure->getMessage(),
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedValueException('The refresh left no token.');
    }
}

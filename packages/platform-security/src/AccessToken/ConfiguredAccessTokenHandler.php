<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\AccessToken;

use GardenManager\Platform\Security\Oidc\AccessTokenHandlerType;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\RS256;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcTokenHandler;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcUserInfoTokenHandler;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Validates an access token with the Symfony handler that OIDC_ACCESS_TOKEN_HANDLER names, built at runtime from
 * the settings of ADR-020, and refuses a token whose "azp" is not one of the accepted audiences.
 *
 * With "oidc" the discovery document has to announce the expected issuer, and the token has to be a JWS signed
 * with RS256 by a key of its JWKS, carry that issuer and name an accepted audience in "aud". An ID token of an
 * accepted client passes as well. With "oidc_user_info" the provider's userinfo endpoint decides.
 */
final readonly class ConfiguredAccessTokenHandler implements AccessTokenHandlerInterface, ResetInterface
{
    private const string CACHE_KEY = 'platform_security.access_token.';

    private OidcTokenHandler|OidcUserInfoTokenHandler $handler;

    public function __construct(
        private OidcSettings $settings,
        HttpClientInterface $httpClient,
        CacheInterface $cache,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $client = $httpClient->withOptions(['base_uri' => $settings->discoveryBaseUri()]);
        $cacheKey = self::CACHE_KEY . $settings->accessTokenHandler->value . '.' . substr(hash('xxh128', $settings->discoveryUrl . "\n" . $settings->issuer), 0, 8);
        if (AccessTokenHandlerType::OidcUserInfo === $settings->accessTokenHandler) {
            $handler = new OidcUserInfoTokenHandler($client, $logger, $settings->subjectClaim);
            $handler->enableDiscovery($cache, $cacheKey);
        } else {
            $handler = new OidcTokenHandler(
                new AlgorithmManager([new RS256()]),
                null,
                $settings->audiences,
                [$settings->issuer],
                $settings->subjectClaim,
                $logger,
                $clock,
                0,
                false,
            );
            $handler->enableDiscovery($cache, [$settings->issuer => $client], $cacheKey);
        }
        $this->handler = $handler;
    }

    public function getUserBadgeFrom(#[SensitiveParameter] string $accessToken): UserBadge
    {
        $badge = $this->handler->getUserBadgeFrom($accessToken);
        $authorizedParty = $badge->getAttributes()['azp'] ?? null;
        if (null !== $authorizedParty && !in_array($authorizedParty, $this->settings->audiences, true)) {
            throw new BadCredentialsException('Invalid credentials.', previous: new RuntimeException(sprintf(
                'The authorized party %s is not an accepted audience.',
                is_string($authorizedParty) ? '"' . $authorizedParty . '"' : get_debug_type($authorizedParty),
            )));
        }

        return $badge;
    }

    public function reset(): void
    {
        $this->handler->reset();
    }
}

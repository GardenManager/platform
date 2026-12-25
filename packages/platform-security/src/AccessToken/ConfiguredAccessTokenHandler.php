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
use Symfony\Component\Security\Http\Oidc\OidcLogoutToken;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Validates an access token with the Symfony handler that OIDC_ACCESS_TOKEN_HANDLER names, built at runtime from
 * the settings of ADR-020, and refuses a token whose "azp", else "client_id", is not one of the accepted audiences.
 *
 * The token of a service, one whose client OIDC_SERVICE_CLIENTS names, is always validated as "oidc" does, whatever the
 * handler of the user tokens is, since OpenID Connect defines no userinfo of a client. Its "aud" may also name a client of
 * a service, and its user is an ApiService.
 *
 * With "oidc" the discovery document has to announce the expected issuer, and the token has to be a JWS signed
 * with RS256 by a key of its JWKS, carry that issuer and name an accepted audience in "aud". An ID token of an
 * accepted client passes as well. With "oidc_user_info" the provider's userinfo endpoint decides.
 *
 * The logout token of a back-channel logout is never an access token, although the provider signs it alike.
 */
final readonly class ConfiguredAccessTokenHandler implements AccessTokenHandlerInterface, ResetInterface
{
    private const string CACHE_KEY = 'platform_security.access_token.';
    /** The types of a logout token (OpenID Connect Back-Channel Logout 1.0, section 2.4); not every provider sets one. */
    private const array LOGOUT_TYPES = ['logout+jwt', 'application/logout+jwt'];

    private OidcTokenHandler|OidcUserInfoTokenHandler $handler;
    private OidcTokenHandler $serviceHandler;

    public function __construct(
        private OidcSettings $settings,
        HttpClientInterface $httpClient,
        CacheInterface $cache,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $client = $httpClient->withOptions(['base_uri' => $settings->discoveryBaseUri()]);
        if (AccessTokenHandlerType::OidcUserInfo === $settings->accessTokenHandler) {
            $handler = new OidcUserInfoTokenHandler($client, $logger, $settings->subjectClaim);
            $handler->enableDiscovery($cache, self::cacheKey($settings, AccessTokenHandlerType::OidcUserInfo));
        } else {
            $handler = self::jwtHandler($settings, $settings->audiences, $settings->subjectClaim, $client, $cache, $clock, $logger);
        }
        $this->handler = $handler;
        $clientIds = array_map(strval(...), array_keys($settings->serviceClients));
        $this->serviceHandler = self::jwtHandler($settings, [...$settings->audiences, ...$clientIds], 'sub', $client, $cache, $clock, $logger);
    }

    public function getUserBadgeFrom(#[SensitiveParameter] string $accessToken): UserBadge
    {
        $claims = self::unverifiedPart($accessToken, 1);
        $type = self::unverifiedPart($accessToken, 0)['typ'] ?? null;
        $events = $claims['events'] ?? null;
        if ((is_string($type) && in_array(strtolower($type), self::LOGOUT_TYPES, true)) || (is_array($events) && array_key_exists(OidcLogoutToken::EVENT, $events))) {
            throw self::refused('A logout token is no access token.');
        }
        if (null !== $this->serviceOf($claims)) {
            return $this->serviceBadge($this->serviceHandler->getUserBadgeFrom($accessToken)->getAttributes() ?? []);
        }
        $badge = $this->handler->getUserBadgeFrom($accessToken);
        $claims = $badge->getAttributes() ?? [];
        $authorizedParty = self::clientOf($claims);
        if (null !== $authorizedParty && !in_array($authorizedParty, $this->settings->audiences, true)) {
            throw self::refused(sprintf('The authorized party %s is not an accepted audience.', is_string($authorizedParty) ? '"' . $authorizedParty . '"' : get_debug_type($authorizedParty)));
        }
        // A userinfo endpoint may answer the opaque token of a service, which names no user, with the client in "aud" only.
        $clients = AccessTokenHandlerType::OidcUserInfo === $this->settings->accessTokenHandler && null === $authorizedParty ? $claims['aud'] ?? [] : [];
        foreach ((array) $clients as $clientId) {
            if (is_string($clientId) && isset($this->settings->serviceClients[$clientId])) {
                throw self::refused(sprintf('The token of the service client "%s" is no signed JWT that names its client.', $clientId));
            }
        }

        return $badge;
    }

    public function reset(): void
    {
        $this->handler->reset();
        $this->serviceHandler->reset();
    }

    /**
     * @param list<string> $audiences
     */
    private static function jwtHandler(
        OidcSettings $settings,
        array $audiences,
        string $claim,
        HttpClientInterface $client,
        CacheInterface $cache,
        ?ClockInterface $clock,
        ?LoggerInterface $logger,
    ): OidcTokenHandler {
        $handler = new OidcTokenHandler(new AlgorithmManager([new RS256()]), null, $audiences, [$settings->issuer], $claim, $logger, $clock, 0, false);
        $handler->enableDiscovery($cache, [$settings->issuer => $client], self::cacheKey($settings, AccessTokenHandlerType::Oidc));

        return $handler;
    }

    private static function cacheKey(OidcSettings $settings, AccessTokenHandlerType $type): string
    {
        return self::CACHE_KEY . $type->value . '.' . substr(hash('xxh128', $settings->discoveryUrl . "\n" . $settings->issuer), 0, 8);
    }

    /**
     * The header (0) or the claims (1) of a JWT, before the handler verifies it; nothing for a token of another form.
     *
     * @param 0|1 $part
     *
     * @return array<mixed>
     */
    private static function unverifiedPart(#[SensitiveParameter] string $token, int $part): array
    {
        $parts = explode('.', $token);
        $json = 3 === count($parts) ? base64_decode(strtr($parts[$part], '-_', '+/'), true) : false;
        $members = false === $json ? null : json_decode($json, true);

        return is_array($members) ? $members : [];
    }

    /**
     * The client a token was issued to: "azp", else "client_id" (RFC 9068).
     *
     * @param array<mixed> $claims
     */
    private static function clientOf(array $claims): mixed
    {
        return $claims['azp'] ?? $claims['client_id'] ?? null;
    }

    /**
     * The service that the client of a token names.
     *
     * @param array<mixed> $claims
     *
     * @return non-empty-string|null
     */
    private function serviceOf(array $claims): ?string
    {
        $clientId = self::clientOf($claims);

        return is_string($clientId) ? $this->settings->serviceClients[$clientId] ?? null : null;
    }

    /**
     * @param array<mixed> $claims verified
     */
    private function serviceBadge(array $claims): UserBadge
    {
        $service = new ApiService($this->serviceOf($claims) ?? throw self::refused('The token names no client of a service.'));

        return new UserBadge($service->getUserIdentifier(), static fn(): ApiService => $service, $claims);
    }

    private static function refused(string $reason): BadCredentialsException
    {
        return new BadCredentialsException('Invalid credentials.', previous: new RuntimeException($reason));
    }
}

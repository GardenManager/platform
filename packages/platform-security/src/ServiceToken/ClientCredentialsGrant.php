<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use GardenManager\Platform\Security\Oidc\OidcSettings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Asks the token endpoint that discovery announces for an access token with the client credentials grant (RFC 6749,
 * section 4.4), the client authenticated by HTTP Basic. It keeps no token.
 */
final readonly class ClientCredentialsGrant implements ResetInterface
{
    /** Seconds one request may take, connecting included. */
    public const float TIMEOUT = 5.0;

    private const string CACHE_KEY = 'platform_security.service_token.';

    private HttpClientInterface $http;
    private OidcDiscovery $discovery;

    public function __construct(
        private ServiceClient $client,
        OidcSettings $settings,
        HttpClientInterface $http,
        CacheInterface $cache,
        private ClockInterface $clock,
    ) {
        $this->http = $http->withOptions(['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT, 'max_redirects' => 0]);
        $this->discovery = new OidcDiscovery(
            $this->http,
            $cache,
            $settings->discoveryUrl,
            cacheKey: self::CACHE_KEY . substr(hash('xxh128', $settings->discoveryUrl), 0, 8),
            checkedEndpoints: ['token_endpoint'],
        );
    }

    /**
     * @throws ServiceTokenUnavailable
     */
    public function request(): ServiceToken
    {
        $body = ['grant_type' => 'client_credentials'];
        if (null !== $this->client->audience) {
            $body['audience'] = $this->client->audience;
        }
        $issuedAt = $this->clock->now()->getTimestamp();
        try {
            $response = $this->http->request('POST', $this->discovery->getSecureEndpoint('token_endpoint'), [
                // RFC 6749, section 2.3.1: both are form-encoded before they are joined.
                'auth_basic' => [urlencode($this->client->id), urlencode($this->client->secret)],
                'headers' => ['Accept' => 'application/json'],
                'body' => $body,
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                throw $this->failed(sprintf('it answered with status %d.', $status));
            }
            $answer = $response->toArray(false);
        } catch (ServiceTokenUnavailable $exception) {
            throw $exception;
        } catch (DecodingExceptionInterface) {
            throw $this->failed('it answered without a JSON object.');
        } catch (AuthenticationException) {
            throw $this->failed('its discovery document cannot be used.');
        } catch (ExceptionInterface $exception) {
            throw $this->failed($exception->getMessage());
        }

        $token = $answer['access_token'] ?? null;
        $type = $answer['token_type'] ?? null;
        if (!is_string($token) || '' === $token || !is_string($type) || 'bearer' !== strtolower($type)) {
            throw $this->failed('its answer has no bearer token.');
        }
        $lifetime = $answer['expires_in'] ?? null;
        if (!is_int($lifetime) || $lifetime < 1) {
            throw $this->failed('its answer does not say how long the token lives.');
        }

        return ServiceToken::issued($token, $issuedAt, $lifetime);
    }

    public function reset(): void
    {
        $this->discovery->reset();
    }

    private function failed(string $reason): ServiceTokenUnavailable
    {
        return ServiceTokenUnavailable::provider($this->client->id, $reason);
    }
}

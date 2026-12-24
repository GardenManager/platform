<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The client of oidc_login whose refresh tells a refusal of the token endpoint from an outage by the status of the
 * answer, whatever its body.
 */
final readonly class RefreshClient implements OidcClientInterface
{
    /** The answers of 400 to 499 that ask for another attempt. */
    private const array RETRYABLE = [408, 429];

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.client.' . LoginEntryPoint::FIREWALL)]
        private OidcClientInterface $client,
    ) {}

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     *
     * @throws LoginExpired       when the token endpoint refuses the refresh token or the client, or issues no bearer token
     * @throws RefreshUnavailable when it does not answer the request or cannot right now
     */
    public function refreshToken(#[SensitiveParameter] string $refreshToken, array $scopes = []): array
    {
        $body = ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken];
        if ([] !== $scopes) {
            $body['scope'] = implode(' ', $scopes);
        }

        try {
            $response = $this->client->request('token_endpoint', $body);
            $status = $response->getStatusCode();
            if ($status >= 400 && $status < 500 && !in_array($status, self::RETRYABLE, true)) {
                throw LoginExpired::refused(sprintf('it answered with status %d.', $status));
            }
            if (200 !== $status) {
                throw RefreshUnavailable::provider(sprintf('it answered with status %d.', $status));
            }
            $tokens = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw RefreshUnavailable::provider('it answered without a JSON object.');
        } catch (AuthenticationException) {
            throw RefreshUnavailable::provider('the discovery document cannot be used.');
        } catch (RefreshUnavailable $exception) {
            throw $exception;
        } catch (ExceptionInterface $exception) {
            throw RefreshUnavailable::provider($exception->getMessage());
        }
        // As the client of oidc_login does at the login: a missing type passes.
        $type = $tokens['token_type'] ?? '';
        if (!is_string($type) || !in_array(strtolower($type), ['', 'bearer'], true)) {
            throw LoginExpired::refused('it issued no bearer token.');
        }

        $named = [];
        foreach ($tokens as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function request(string $endpoint, array $body = [], array $options = []): ResponseInterface
    {
        return $this->client->request($endpoint, $body, $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeCode(string $code, string $redirectUri, ?string $codeVerifier = null): array
    {
        return $this->client->exchangeCode($code, $redirectUri, $codeVerifier);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchUserInfo(#[SensitiveParameter] string $accessToken): array
    {
        return $this->client->fetchUserInfo($accessToken);
    }

    public function getClientAuthenticationMethod(): string
    {
        return $this->client->getClientAuthenticationMethod();
    }
}

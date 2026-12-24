<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The client of oidc_login, which marks the request once the exchange of its code begins: oidc_login throws the same
 * exception type before and after it.
 */
#[AsDecorator('security.authenticator.oidc_login.client.' . LoginEntryPoint::FIREWALL)]
final readonly class MarkCodeExchange implements OidcClientInterface
{
    private const string BEGUN = '_authentication.code_exchange';

    public function __construct(
        private OidcClientInterface $client,
        private RequestStack $requests,
    ) {}

    public static function hasBegun(Request $request): bool
    {
        return $request->attributes->getBoolean(self::BEGUN);
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeCode(#[SensitiveParameter] string $code, string $redirectUri, #[SensitiveParameter] ?string $codeVerifier = null): array
    {
        $this->requests->getMainRequest()?->attributes->set(self::BEGUN, true);

        return $this->client->exchangeCode($code, $redirectUri, $codeVerifier);
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    public function refreshToken(#[SensitiveParameter] string $refreshToken, array $scopes = []): array
    {
        return $this->client->refreshToken($refreshToken, $scopes);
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
    public function fetchUserInfo(#[SensitiveParameter] string $accessToken): array
    {
        return $this->client->fetchUserInfo($accessToken);
    }

    public function getClientAuthenticationMethod(): string
    {
        return $this->client->getClientAuthenticationMethod();
    }
}

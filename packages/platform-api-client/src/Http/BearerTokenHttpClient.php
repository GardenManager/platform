<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Http;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends the access token of the source as the bearer token of every request; without one the request goes without.
 * Decorate only the clients of the service APIs with it: every request through it carries the token.
 */
final class BearerTokenHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public function __construct(
        HttpClientInterface $client,
        private readonly AccessTokenSource $tokens,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $token = $this->tokens->accessToken();
        if (null !== $token) {
            $options['auth_bearer'] = $token;
        }

        return $this->client->request($method, $url, $options);
    }
}

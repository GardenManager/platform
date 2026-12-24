<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends a request once more when the API refused its access token and the session has another one by then: a provider
 * may revoke the earlier access token as soon as it refreshes the tokens, while a parallel request still uses it. An
 * API that answers 401 did nothing, so any method is sent again. It waits for the status of every response.
 */
final class RetryWithRefreshedToken implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    /**
     * @param HttpClientInterface $client sends the token of $tokens with every request
     */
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
        $used = $this->tokens->accessToken();
        $response = $this->client->request($method, $url, $options);
        if (null === $used || 401 !== $response->getStatusCode()) {
            return $response;
        }
        $current = $this->tokens->accessToken();
        if (null === $current || hash_equals($used, $current)) {
            return $response;
        }
        $response->cancel();

        return $this->client->request($method, $url, $options);
    }
}

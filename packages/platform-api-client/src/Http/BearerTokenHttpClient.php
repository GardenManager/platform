<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Http;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use InvalidArgumentException;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends the access token of the source as the bearer token of every request; without one the request goes without.
 * Decorate only the scoped client of a service API with it: it takes relative URLs only, which that client resolves
 * under its base URI, and refuses an absolute or network-path URL, which could lead the token to another host.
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
        if (1 === preg_match('~^([a-z][a-z0-9+.-]*:|//|\\\\)~i', $url)) {
            throw new InvalidArgumentException(sprintf('%s is not relative; a bearer token goes only to the base URI of its client.', $url));
        }
        $token = $this->tokens->accessToken();
        if (null !== $token) {
            $options['auth_bearer'] = $token;
        }

        return $this->client->request($method, $url, $options);
    }
}

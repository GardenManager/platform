<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Fixture;

use Closure;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A provider whose discovery document announces a token endpoint, as the response factory of a MockHttpClient. It keeps
 * the requests to that endpoint and answers each with a token of its own, or as $answer does.
 */
final class TokenEndpoint
{
    public const string URL = 'https://oidc.test/application/o/token/';

    /** @var list<array{method: string, url: string, headers: array<mixed>, body: mixed, max_redirects: mixed, max_duration: mixed}> */
    public array $requests = [];

    /**
     * @param (Closure(int): MockResponse)|null $answer takes the number of the request, from 1
     */
    public function __construct(
        public ?Closure $answer = null,
        private readonly int $lifetime = 300,
    ) {}

    public static function settings(): OidcSettings
    {
        return OidcSettings::fromEnvironment(StubOidcProvider::DISCOVERY_URL, StubOidcProvider::ISSUER, 'web', 'sub', 'oidc');
    }

    public function requested(): int
    {
        return count($this->requests);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        if (StubOidcProvider::DISCOVERY_URL === $url) {
            return new JsonMockResponse(['issuer' => StubOidcProvider::ISSUER, 'token_endpoint' => self::URL]);
        }
        $headers = $options['normalized_headers'] ?? [];
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => is_array($headers) ? $headers : [],
            'body' => $options['body'] ?? null,
            'max_redirects' => $options['max_redirects'] ?? null,
            'max_duration' => $options['max_duration'] ?? null,
        ];
        $number = count($this->requests);

        return null === $this->answer ? self::token('token-' . $number, $this->lifetime) : ($this->answer)($number);
    }

    public static function token(string $token, int $lifetime): MockResponse
    {
        return new JsonMockResponse(['access_token' => $token, 'token_type' => 'bearer', 'expires_in' => $lifetime]);
    }
}

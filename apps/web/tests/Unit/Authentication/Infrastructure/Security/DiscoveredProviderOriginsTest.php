<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\DiscoveredProviderOrigins;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

#[CoversClass(DiscoveredProviderOrigins::class)]
final class DiscoveredProviderOriginsTest extends TestCase
{
    private const string ISSUER = 'https://id.example/realm';
    private const string DISCOVERY = 'https://id.example/realm/.well-known/openid-configuration';

    private int $requests = 0;

    public function testTheyAreThoseOfTheEndpointsThatTheBrowserVisitsEachOnce(): void
    {
        self::assertSame(['https://login.example:8443', 'https://id.example'], $this->origins([
            'authorization_endpoint' => 'https://LOGIN.example:8443/authorize?a=b',
            'end_session_endpoint' => 'https://id.example/logout',
            'token_endpoint' => 'https://token.example/token',
        ])->all());
        self::assertSame(['https://id.example'], $this->origins([
            'authorization_endpoint' => 'https://id.example/authorize',
            'end_session_endpoint' => 'https://id.example/logout',
        ])->all());
        self::assertSame(['https://id.example'], $this->origins(['authorization_endpoint' => 'https://id.example/authorize'])->all());
    }

    public function testAnEndpointCannotAddToThePolicy(): void
    {
        self::assertSame([], $this->origins([
            'authorization_endpoint' => "https://id.example; script-src 'unsafe-inline'/authorize",
            'end_session_endpoint' => 'javascript:alert(1)',
        ])->all());
    }

    public function testTheAnswerIsKeptAlsoWhenDiscoveryFailsWithTheOriginOfTheIssuer(): void
    {
        $origins = $this->origins(null);

        self::assertSame(['https://id.example'], $origins->all());
        self::assertSame(['https://id.example'], $origins->all());
        self::assertSame(1, $this->requests);
    }

    /**
     * @param array<string, string>|null $endpoints null for a provider that does not answer
     */
    private function origins(?array $endpoints): DiscoveredProviderOrigins
    {
        $client = new MockHttpClient(function () use ($endpoints): MockResponse {
            ++$this->requests;

            return null === $endpoints
                ? new MockResponse('', ['http_code' => 503])
                : new MockResponse(json_encode(['issuer' => self::ISSUER, ...$endpoints], JSON_THROW_ON_ERROR));
        });

        return new DiscoveredProviderOrigins(new OidcDiscovery($client, new NullAdapter(), self::DISCOVERY, self::ISSUER), new ArrayAdapter(), new NullLogger(), self::ISSUER, self::DISCOVERY);
    }
}

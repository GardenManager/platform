<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\Http;

use Closure;
use GardenManager\Platform\ApiClient\AccessTokenSource;
use GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(BearerTokenHttpClient::class)]
final class BearerTokenHttpClientTest extends TestCase
{
    /** @var list<list<string>|null> the authorization headers sent */
    private array $sent = [];
    private ?string $token = 'eyJhbGciOiJSUzI1NiJ9.first.signature';

    public function testEveryRequestCarriesTheTokenOfTheSourceAtThatMoment(): void
    {
        $client = new BearerTokenHttpClient($this->transport(), $this->source());

        $client->request('GET', 'https://api.test/v1/me')->getStatusCode();
        $this->token = 'eyJhbGciOiJSUzI1NiJ9.second.signature';
        $client->request('POST', 'https://api.test/v1/me/session')->getStatusCode();

        self::assertSame([
            ['Authorization: Bearer eyJhbGciOiJSUzI1NiJ9.first.signature'],
            ['Authorization: Bearer eyJhbGciOiJSUzI1NiJ9.second.signature'],
        ], $this->sent);
    }

    public function testWithoutATokenTheRequestGoesWithoutAuthorization(): void
    {
        $this->token = null;

        new BearerTokenHttpClient($this->transport(), $this->source())->request('GET', 'https://api.test/v1/me')->getStatusCode();

        self::assertSame([null], $this->sent);
    }

    public function testAClientWithOtherOptionsStillCarriesTheToken(): void
    {
        $client = new BearerTokenHttpClient($this->transport(), $this->source())->withOptions(['base_uri' => 'https://api.test/identity/']);

        $client->request('GET', 'v1/me')->getStatusCode();

        self::assertSame([['Authorization: Bearer eyJhbGciOiJSUzI1NiJ9.first.signature']], $this->sent);
    }

    private function transport(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $authorization = $headers['authorization'] ?? null;
            $this->sent[] = is_array($authorization) ? array_values(array_filter($authorization, is_string(...))) : null;

            return new MockResponse('{}');
        });
    }

    private function source(): AccessTokenSource
    {
        return new readonly class (fn(): ?string => $this->token) implements AccessTokenSource {
            /**
             * @param Closure(): ?string $token
             */
            public function __construct(private Closure $token) {}

            public function accessToken(): ?string
            {
                return ($this->token)();
            }
        };
    }
}

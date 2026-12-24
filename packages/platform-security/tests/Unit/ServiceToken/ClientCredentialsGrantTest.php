<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\ServiceToken;

use GardenManager\Platform\Security\ServiceToken\ClientCredentialsGrant;
use GardenManager\Platform\Security\ServiceToken\ServiceClient;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenUnavailable;
use GardenManager\Platform\Security\Tests\Fixture\TokenEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(ClientCredentialsGrant::class)]
#[CoversClass(ServiceTokenUnavailable::class)]
final class ClientCredentialsGrantTest extends TestCase
{
    private const string SECRET = 'a secret:with+signs';

    public function testAsksTheAnnouncedEndpointWithTheClientInTheAuthorizationHeader(): void
    {
        $provider = new TokenEndpoint();

        $token = $this->grant($provider)->request();

        self::assertSame(['token-1', 1300], [$token->value, $token->expiresAt]);
        self::assertCount(1, $provider->requests);
        ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body] = $provider->requests[0];
        self::assertSame(['POST', TokenEndpoint::URL, 'grant_type=client_credentials'], [$method, $url, $body]);
        self::assertSame(['Authorization: Basic ' . base64_encode('service-audit:' . urlencode(self::SECRET))], $headers['authorization'] ?? null);
        self::assertSame([0, 5.0], [$provider->requests[0]['max_redirects'], $provider->requests[0]['max_duration']]);
    }

    public function testAsksForTheAudienceOfTheSettings(): void
    {
        $provider = new TokenEndpoint();

        $this->grant($provider, 'garden-manager-web')->request();

        self::assertSame('grant_type=client_credentials&audience=garden-manager-web', $provider->requests[0]['body'] ?? null);
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function failures(): iterable
    {
        $token = ['access_token' => 'the-token', 'token_type' => 'Bearer', 'expires_in' => 300];
        yield 'a refused client' => [new JsonMockResponse(['error' => 'invalid_client', 'error_description' => self::SECRET], ['http_code' => 401]), 'it answered with status 401.'];
        yield 'an outage' => [new MockResponse(self::SECRET, ['http_code' => 503]), 'it answered with status 503.'];
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://other.test/']]), 'it answered with status 302.'];
        yield 'no answer' => [new MockResponse('', ['error' => 'Connection refused']), 'Connection refused'];
        yield 'no JSON' => [new MockResponse('the-token'), 'it answered without a JSON object.'];
        yield 'no token' => [new JsonMockResponse(['access_token' => ''] + $token), 'its answer has no bearer token.'];
        yield 'another type of token' => [new JsonMockResponse(['token_type' => 'DPoP'] + $token), 'its answer has no bearer token.'];
        yield 'no lifetime' => [new JsonMockResponse(['expires_in' => null] + $token), 'its answer does not say how long the token lives.'];
        yield 'an expired token' => [new JsonMockResponse(['expires_in' => 0] + $token), 'its answer does not say how long the token lives.'];
    }

    #[DataProvider('failures')]
    public function testAFailureNamesTheClientAndTheReasonAndNoSecret(MockResponse $answer, string $reason): void
    {
        try {
            $this->grant(new TokenEndpoint(static fn(): MockResponse => $answer))->request();
            self::fail('The grant returned a token.');
        } catch (ServiceTokenUnavailable $exception) {
            self::assertStringStartsWith('The provider issued no access token to the client "service-audit": ', $exception->getMessage());
            self::assertStringContainsString($reason, $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString(self::SECRET, (string) $exception);
            self::assertStringNotContainsString('the-token', (string) $exception);
        }
    }

    public function testADiscoveryDocumentWithoutATokenEndpointIsAFailure(): void
    {
        $http = new MockHttpClient(new JsonMockResponse(['issuer' => 'https://oidc.test/']));
        $grant = new ClientCredentialsGrant(ServiceClient::fromEnvironment('service-audit', self::SECRET, ''), TokenEndpoint::settings(), $http, new ArrayAdapter(), new MockClock('@1000'));

        $this->expectExceptionObject(ServiceTokenUnavailable::provider('service-audit', 'its discovery document cannot be used.'));

        $grant->request();
    }

    private function grant(TokenEndpoint $provider, string $audience = ''): ClientCredentialsGrant
    {
        return new ClientCredentialsGrant(
            ServiceClient::fromEnvironment('service-audit', self::SECRET, $audience),
            TokenEndpoint::settings(),
            new MockHttpClient($provider),
            new ArrayAdapter(),
            new MockClock('@1000'),
        );
    }
}

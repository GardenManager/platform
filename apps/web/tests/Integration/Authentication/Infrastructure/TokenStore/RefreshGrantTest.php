<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use Closure;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\LoginExpired;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshClient;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshGrant;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RefreshUnavailable;
use GardenManager\Web\Tests\Fixture\Services;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What an answer of the provider means for the login of the session.
 */
#[CoversClass(RefreshGrant::class)]
#[CoversClass(RefreshClient::class)]
#[CoversClass(LoginExpired::class)]
#[CoversClass(RefreshUnavailable::class)]
final class RefreshGrantTest extends KernelTestCase
{
    use Services;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';

    private string $refreshToken;

    protected function setUp(): void
    {
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        $this->refreshToken = 'refresh-' . bin2hex(random_bytes(8));
    }

    /**
     * @return iterable<string, array{Closure(): MockResponse, class-string<RuntimeException>}>
     */
    public static function answers(): iterable
    {
        yield 'a refused refresh token' => [static fn(): MockResponse => StubOidcProvider::refusal('invalid_grant'), LoginExpired::class];
        yield 'a client that may not refresh' => [static fn(): MockResponse => StubOidcProvider::refusal('unauthorized_client'), LoginExpired::class];
        yield 'refused client credentials' => [static fn(): MockResponse => StubOidcProvider::refusal('invalid_client', 401), LoginExpired::class];
        yield 'a refusal without a body' => [static fn(): MockResponse => new MockResponse('', ['http_code' => 400]), LoginExpired::class];
        yield 'a refusal of a proxy' => [static fn(): MockResponse => new MockResponse('<html>', ['http_code' => 403, 'response_headers' => ['Content-Type' => 'text/html']]), LoginExpired::class];
        yield 'a token of another type' => [static fn(): MockResponse => self::json(['access_token' => 'new', 'token_type' => 'DPoP']), LoginExpired::class];
        yield 'an answer without an access token' => [static fn(): MockResponse => self::json(['token_type' => 'Bearer']), LoginExpired::class];
        yield 'an ID token of another user' => [static fn(): MockResponse => self::tokens(['sub' => 'another-user']), LoginExpired::class];
        yield 'an ID token for another client' => [static fn(): MockResponse => self::tokens(['aud' => 'another-client']), LoginExpired::class];
        yield 'an expired ID token' => [static fn(): MockResponse => self::tokens(['exp' => 1]), LoginExpired::class];
        yield 'a request timeout' => [static fn(): MockResponse => new MockResponse('', ['http_code' => 408]), RefreshUnavailable::class];
        yield 'too many requests' => [static fn(): MockResponse => new MockResponse('', ['http_code' => 429]), RefreshUnavailable::class];
        yield 'an internal error' => [static fn(): MockResponse => new MockResponse('', ['http_code' => 500]), RefreshUnavailable::class];
        yield 'a proxy without the provider' => [static fn(): MockResponse => new MockResponse('<html>', ['http_code' => 502]), RefreshUnavailable::class];
        yield 'a redirect' => [static fn(): MockResponse => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://oidc.test/maintenance']]), RefreshUnavailable::class];
        yield 'a page in place of the tokens' => [static fn(): MockResponse => new MockResponse('<html>', ['response_headers' => ['Content-Type' => 'text/html']]), RefreshUnavailable::class];
        yield 'a failed connection' => [static fn(): MockResponse => new MockResponse('', ['error' => 'Could not connect']), RefreshUnavailable::class];
        yield 'a timeout' => [static fn(): MockResponse => new MockResponse((static function (): iterable {
            yield '';
        })()), RefreshUnavailable::class];
    }

    /**
     * @param Closure(): MockResponse        $answer
     * @param class-string<RuntimeException> $expected
     */
    #[DataProvider('answers')]
    public function testOnlyAProviderThatRefusesEndsTheLogin(Closure $answer, string $expected): void
    {
        StubOidcProvider::answerRefresh($answer);

        self::assertInstanceOf($expected, $this->failure());
    }

    public function testATokenEndpointThatDiscoverySpellsInAnotherWayRefusesTheSame(): void
    {
        StubOidcProvider::announceTokenEndpoint('https://OIDC.test:443/token');
        StubOidcProvider::answerRefresh(static fn(): MockResponse => StubOidcProvider::refusal('unauthorized_client'));

        self::assertInstanceOf(LoginExpired::class, $this->failure());
    }

    public function testADiscoveryDocumentThatCannotBeReadIsNoRefusal(): void
    {
        StubOidcProvider::answer(StubOidcProvider::DISCOVERY, new MockResponse('', ['http_code' => 404]));

        self::assertInstanceOf(RefreshUnavailable::class, $this->failure());
        self::assertSame(0, StubOidcProvider::acceptedRefreshes());
    }

    public function testKeysThatCannotBeReadAreNoRefusal(): void
    {
        StubOidcProvider::answer(StubOidcProvider::JWKS, new MockResponse('', ['http_code' => 404]));

        self::assertInstanceOf(RefreshUnavailable::class, $this->failure());
    }

    public function testNoExceptionQuotesTheProvider(): void
    {
        foreach ([400, 503] as $status) {
            StubOidcProvider::answerRefresh(static fn(array $form): MockResponse => self::json(['error' => 'invalid_request', 'title' => 'Bad token', 'detail' => $form['refresh_token'] ?? ''], $status));

            $failure = $this->failure();

            self::assertStringNotContainsString($this->refreshToken, $failure->getMessage());
            self::assertStringContainsString((string) $status, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    private function failure(): RuntimeException
    {
        try {
            self::service(RefreshGrant::class)->refresh(new OidcTokens('access', StubOidcProvider::idToken(), $this->refreshToken, time(), time()));
        } catch (LoginExpired|RefreshUnavailable $failure) {
            return $failure;
        }
        self::fail('The refresh succeeded.');
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function tokens(array $claims): MockResponse
    {
        return self::json(['access_token' => 'new', 'token_type' => 'Bearer', 'expires_in' => 300, 'id_token' => StubOidcProvider::idToken($claims)]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }
}

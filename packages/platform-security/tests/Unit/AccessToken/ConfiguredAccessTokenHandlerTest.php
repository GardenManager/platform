<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\AccessToken;

use GardenManager\Platform\Security\AccessToken\ApiService;
use GardenManager\Platform\Security\AccessToken\ConfiguredAccessTokenHandler;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

#[CoversClass(ConfiguredAccessTokenHandler::class)]
#[CoversClass(ApiService::class)]
#[CoversClass(StubOidcProvider::class)]
final class ConfiguredAccessTokenHandlerTest extends TestCase
{
    private const string SUBJECT = '2b1d7f4e-0c3a-4e5b-9f6d-8a7c6b5e4d3f';

    public function testAcceptsAnAccessTokenOfTheProviderAndKeepsItsClaims(): void
    {
        $badge = $this->handler()->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['name' => 'Alice Example']));

        self::assertSame(self::SUBJECT, $badge->getUserIdentifier());
        self::assertSame('Alice Example', $badge->getAttributes()['name'] ?? null);
        self::assertSame(StubOidcProvider::ISSUER, $badge->getAttributes()['iss'] ?? null);
    }

    public function testAcceptsAnAudienceListNamingAnAcceptedClient(): void
    {
        $badge = $this->handler()->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['aud' => ['other', 'web']]));

        self::assertSame(self::SUBJECT, $badge->getUserIdentifier());
    }

    public function testAcceptsATokenWithoutAnAuthorizedParty(): void
    {
        $badge = $this->handler()->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['azp' => null]));

        self::assertSame(self::SUBJECT, $badge->getUserIdentifier());
    }

    public function testTheSubjectComesFromTheConfiguredClaim(): void
    {
        $badge = $this->handler(subjectClaim: 'uid')->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['uid' => 'alice-uid']));

        self::assertSame('alice-uid', $badge->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'expired' => [StubOidcProvider::accessToken(self::SUBJECT, ['iat' => time() - 600, 'exp' => time() - 300])];
        yield 'of another issuer' => [StubOidcProvider::accessToken(self::SUBJECT, ['iss' => 'https://other.test/'])];
        yield 'for an audience outside the list' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'other', 'azp' => null])];
        yield 'for an audience outside the list from an accepted party' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'other', 'azp' => 'web'])];
        yield 'without an audience' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => null])];
        yield 'signed with another key' => [StubOidcProvider::accessTokenOfAnotherKey(self::SUBJECT)];
        yield 'without a subject' => [StubOidcProvider::accessToken('', ['sub' => null])];
        yield 'not a JWT' => ['stub-opaque-token'];
    }

    #[DataProvider('refusedTokens')]
    public function testRefusesAToken(string $token): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->handler()->getUserBadgeFrom($token);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function logoutTokens(): iterable
    {
        foreach (['oidc', 'oidc_user_info'] as $handler) {
            yield 'by its type and event, ' . $handler => [StubOidcProvider::logoutToken(self::SUBJECT), $handler];
            yield 'by its type alone, ' . $handler => [StubOidcProvider::logoutToken(self::SUBJECT, 'application/Logout+JWT', false), $handler];
            yield 'by its event alone, ' . $handler => [StubOidcProvider::logoutToken(self::SUBJECT, 'JWT'), $handler];
        }
    }

    #[DataProvider('logoutTokens')]
    public function testRefusesALogoutToken(string $token, string $handler): void
    {
        try {
            $this->handler(handler: $handler)->getUserBadgeFrom($token);
            self::fail('The token was accepted.');
        } catch (BadCredentialsException $exception) {
            self::assertSame('A logout token is no access token.', $exception->getPrevious()?->getMessage());
        }
    }

    public function testRefusesAnAuthorizedPartyOutsideTheAudiences(): void
    {
        $token = StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'web', 'azp' => 'other']);

        try {
            $this->handler()->getUserBadgeFrom($token);
            self::fail('The token was accepted.');
        } catch (BadCredentialsException $exception) {
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            self::assertSame('The authorized party "other" is not an accepted audience.', $exception->getPrevious()->getMessage());
        }
    }

    public function testRefusesEveryTokenWhenTheDiscoveryDocumentAnnouncesAnotherIssuer(): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->handler(issuer: 'https://other.test/')->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['iss' => 'https://other.test/']));
    }

    public function testUserinfoAcceptsWhatTheProviderAnswersWithoutCheckingIssuerOrAudience(): void
    {
        $handler = $this->handler(handler: 'oidc_user_info');
        $token = StubOidcProvider::accessToken(self::SUBJECT, ['iss' => 'https://other.test/', 'aud' => 'other', 'name' => 'Alice Example']);

        $badge = $handler->getUserBadgeFrom($token);
        $handler->reset();

        self::assertSame(self::SUBJECT, $badge->getUserIdentifier());
        self::assertSame('Alice Example', $badge->getAttributes()['name'] ?? null);
    }

    public function testUserinfoRefusesATokenTheProviderRefuses(): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->handler(handler: 'oidc_user_info')->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['iat' => time() - 600, 'exp' => time() - 300]));
    }

    public function testResetLetsTheHandlerReadTheDiscoveryDocumentAgain(): void
    {
        $handler = $this->handler();
        $handler->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT));
        $handler->reset();

        self::assertSame(self::SUBJECT, $handler->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT))->getUserIdentifier());
    }

    public function testAnotherDiscoveryUrlDoesNotReadTheCachedDocumentOfTheFirst(): void
    {
        $cache = new ArrayAdapter();
        $this->handler(handler: 'oidc_user_info', cache: $cache)->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT));

        $this->expectException(BadCredentialsException::class);

        $this->handler(handler: 'oidc_user_info', cache: $cache, discoveryUrl: 'https://oidc.test/application/o/gone/.well-known/openid-configuration')
            ->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT));
    }

    public function testATokenOfAUserMayAlsoNameTheClientOfAServiceAsAnAudience(): void
    {
        $badge = $this->handler()->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['aud' => ['web', 'service-audit']]));

        self::assertSame(self::SUBJECT, $badge->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function handlers(): iterable
    {
        yield 'a cell with JWT access tokens' => ['oidc'];
        yield 'a cell with opaque access tokens' => ['oidc_user_info'];
    }

    #[DataProvider('handlers')]
    public function testATokenOfAServiceClientNamesItsServiceAndNoUser(string $handler): void
    {
        $handler = $this->handler(handler: $handler);
        $badge = $handler->getUserBadgeFrom(StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'service-audit', 'azp' => 'service-audit']));
        $handler->reset();

        $service = $badge->getUser();
        self::assertInstanceOf(ApiService::class, $service);
        self::assertSame(['audit', 'service:audit', ['ROLE_SERVICE']], [$service->name, $service->getUserIdentifier(), $service->getRoles()]);
        self::assertSame('service:audit', $badge->getUserIdentifier());
    }

    /** As Hydra writes a JWT access token: no azp, a client_id and an audience the client asked for. */
    #[DataProvider('handlers')]
    public function testTheClientIdNamesTheServiceOfATokenWithoutAnAuthorizedParty(string $handler): void
    {
        $token = StubOidcProvider::accessToken('service-audit', ['aud' => ['web'], 'azp' => null, 'client_id' => 'service-audit']);

        self::assertSame('service:audit', $this->handler(handler: $handler)->getUserBadgeFrom($token)->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedServiceTokens(): iterable
    {
        $service = ['aud' => 'service-audit', 'azp' => 'service-audit'];
        $cases = [
            'for another audience' => StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'other'] + $service),
            'without an audience' => StubOidcProvider::accessToken(self::SUBJECT, ['aud' => []] + $service),
            'of another issuer' => StubOidcProvider::accessToken(self::SUBJECT, ['iss' => 'https://other.test/'] + $service),
            'expired' => StubOidcProvider::accessToken(self::SUBJECT, ['iat' => time() - 600, 'exp' => time() - 300] + $service),
            'signed with another key' => StubOidcProvider::accessTokenOfAnotherKey(self::SUBJECT, $service),
        ];
        foreach (['oidc', 'oidc_user_info'] as $handler) {
            foreach ($cases as $case => $token) {
                yield $case . ', ' . $handler => [$token, $handler];
            }
        }
        yield 'of a client nobody listed' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'service-other', 'azp' => 'service-other']), 'oidc'];
        yield 'of a client nobody listed, for the audience of the users' => [StubOidcProvider::accessToken('service-other', ['azp' => null, 'client_id' => 'service-other']), 'oidc'];
        yield 'for the client of a service, of nobody' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'service-audit', 'azp' => null]), 'oidc'];
        yield 'of the client of the users for a service' => [StubOidcProvider::accessToken(self::SUBJECT, ['aud' => 'service-audit']), 'oidc'];
    }

    #[DataProvider('refusedServiceTokens')]
    public function testRefusesATokenOfAService(string $token, string $handler): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->handler(handler: $handler)->getUserBadgeFrom($token);
    }

    public function testAUserinfoAnswerThatNamesAServiceClientIsNoUser(): void
    {
        $http = new MockHttpClient(static fn(string $method, string $url): MockResponse => str_ends_with($url, '/userinfo')
            ? new JsonMockResponse(['sub' => 'service-audit', 'aud' => ['service-audit']])
            : new JsonMockResponse(['issuer' => StubOidcProvider::ISSUER, 'userinfo_endpoint' => 'https://oidc.test/userinfo']));
        $handler = new ConfiguredAccessTokenHandler(
            OidcSettings::fromEnvironment(StubOidcProvider::DISCOVERY_URL, StubOidcProvider::ISSUER, 'web', 'sub', 'oidc_user_info', 'service-audit=audit'),
            $http,
            new ArrayAdapter(),
        );

        $this->expectException(BadCredentialsException::class);

        $handler->getUserBadgeFrom('ory_at_opaque');
    }

    private function handler(
        string $issuer = StubOidcProvider::ISSUER,
        string $subjectClaim = 'sub',
        string $handler = 'oidc',
        ArrayAdapter $cache = new ArrayAdapter(),
        string $discoveryUrl = StubOidcProvider::DISCOVERY_URL,
    ): ConfiguredAccessTokenHandler {
        return new ConfiguredAccessTokenHandler(
            OidcSettings::fromEnvironment($discoveryUrl, $issuer, 'web, api', $subjectClaim, $handler, 'service-identity=identity, service-audit=audit'),
            new MockHttpClient(new StubOidcProvider()),
            $cache,
        );
    }
}

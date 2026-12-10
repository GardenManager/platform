<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Kernel;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The access token check of the firewall in front of every route but the health endpoints, against the stub provider.
 */
#[CoversClass(Kernel::class)]
final class AuthenticationTest extends WebTestCase
{
    use ApiRequests;

    public function testARequestWithoutATokenIsAnUnauthenticatedProblem(): void
    {
        $client = self::createClient();

        $problem = self::call($client, 'GET', '/v1/me');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame(['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], array_intersect_key(
            $problem,
            ['type' => true, 'title' => true, 'status' => true],
        ));
    }

    public function testAnExpiredTokenIsAnUnauthenticatedProblem(): void
    {
        $token = StubOidcProvider::accessToken(self::subject(), ['iat' => time() - 600, 'exp' => time() - 300]);

        $this->assertRefused(self::createClient(), $token);
    }

    public function testATokenOfAnotherIssuerIsAnUnauthenticatedProblem(): void
    {
        $token = StubOidcProvider::accessToken(self::subject(), ['iss' => 'https://other.test/']);

        $this->assertRefused(self::createClient(), $token);
    }

    public function testATokenForAnAudienceOutsideTheAllowListIsAnUnauthenticatedProblem(): void
    {
        $token = StubOidcProvider::accessToken(self::subject(), ['aud' => 'other-client', 'azp' => 'other-client']);

        $this->assertRefused(self::createClient(), $token);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherRefusedTokens(): iterable
    {
        yield 'an authorized party outside the allow-list' => [StubOidcProvider::accessToken(self::subject(), ['azp' => 'other-client'])];
        yield 'signed with a key the provider does not publish' => [StubOidcProvider::accessTokenOfAnotherKey(self::subject())];
        yield 'not a JWT' => ['opaque-token'];
    }

    #[DataProvider('otherRefusedTokens')]
    public function testAnotherRefusedTokenIsAnUnauthenticatedProblem(string $token): void
    {
        $this->assertRefused(self::createClient(), $token);
    }

    public function testTheLoginHookRefusesARequestWithoutAToken(): void
    {
        $client = self::createClient();

        $problem = self::call($client, 'POST', '/v1/me/session');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $problem['type'] ?? null);
    }

    public function testAnotherAuthenticationSchemeIsARequestWithoutAToken(): void
    {
        $client = self::createClient();

        $client->request('GET', '/v1/me', server: ['HTTP_AUTHORIZATION' => 'Basic YWxpY2U6Z2FyZGVu']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    private function assertRefused(KernelBrowser $client, string $token): void
    {
        $problem = self::call($client, 'GET', '/v1/me', $token);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer error="invalid_token"');
        self::assertSame([
            'type' => 'unauthenticated',
            'title' => 'Unauthenticated',
            'status' => 401,
            'detail' => 'The access token is not valid.',
        ], $problem);
    }

    private static function subject(): string
    {
        return Uuid::v4()->toRfc4122();
    }
}

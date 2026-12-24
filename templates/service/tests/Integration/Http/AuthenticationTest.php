<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Http;

use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Skeleton\Kernel;
use GardenManager\Skeleton\Tests\Fixture\Http\ApiRequests;
use GardenManager\Skeleton\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Skeleton\Tests\Fixture\Http\TestUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The access token check of the firewall in front of every route but the health endpoints, against the stub provider,
 * and the membership gate behind it.
 */
#[CoversClass(Kernel::class)]
final class AuthenticationTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    public function testEveryRouteButTheHealthEndpointsRefusesARequestWithoutAToken(): void
    {
        $client = self::createClient();
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        $open = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $path = (string) preg_replace('/\{\w+\}/', self::ID, strtr($route->getPath(), ['{status}' => '500', '{_format}' => 'json']));
            $client->request($route->getMethods()[0] ?? 'GET', $path, server: ['HTTP_ACCEPT' => 'application/json']);
            if (401 !== $client->getResponse()->getStatusCode()) {
                $open[$name] = $path;
            }
        }

        self::assertSame(['/health/live', '/health/ready'], array_values($open));
    }

    public function testARequestWithoutATokenIsAnUnauthenticatedProblem(): void
    {
        $problem = self::call(self::createClient(), 'GET', self::example());

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame(['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], array_intersect_key(
            $problem,
            ['type' => true, 'title' => true, 'status' => true],
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokens(): iterable
    {
        $subject = Uuid::v4()->toRfc4122();
        yield 'expired' => [StubOidcProvider::accessToken($subject, ['iat' => time() - 600, 'exp' => time() - 300])];
        yield 'of another issuer' => [StubOidcProvider::accessToken($subject, ['iss' => 'https://other.test/'])];
        yield 'of a client outside the allow-list' => [StubOidcProvider::accessToken($subject, ['azp' => 'other-client'])];
        yield 'signed with a key the provider does not publish' => [StubOidcProvider::accessTokenOfAnotherKey($subject)];
        yield 'not a JWT' => ['opaque-token'];
    }

    #[DataProvider('refusedTokens')]
    public function testARefusedTokenIsAnUnauthenticatedProblem(string $token): void
    {
        $problem = self::call(self::createClient(), 'GET', self::example(), $token);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer error="invalid_token"');
        self::assertSame('unauthenticated', $problem['type'] ?? null);
    }

    public function testATenantRefusesAUserWhoIsNoMemberAndAService(): void
    {
        $client = self::createClient();
        $service = StubOidcProvider::accessToken('service', ['aud' => 'service-audit', 'azp' => 'service-audit']);

        foreach ([TestUser::create()->accessToken, $service] as $token) {
            $problem = self::call($client, 'GET', self::example(), $token);

            self::assertResponseStatusCodeSame(403);
            self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        }
    }

    public function testProductionRefusesARequestWithoutATokenToo(): void
    {
        // Production writes its log lines to the standard output.
        $_SERVER['LOG_LEVEL'] = 'emergency';
        $kernel = new Kernel('prod', true);
        try {
            $request = Request::create(self::example());
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            self::assertSame(401, $response->getStatusCode());
            self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        } finally {
            $kernel->shutdown();
            unset($_SERVER['LOG_LEVEL']);
        }
    }

    private static function example(): string
    {
        return sprintf('/v1/tenants/%s/examples/%s', new Ulid(), new Ulid());
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Kernel;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenantSwitchAudit;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Security\AccessToken\ApiService;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Requests with the access token of a service, which belongs to no user: OIDC_SERVICE_CLIENTS maps its client to audit.
 */
#[CoversClass(Kernel::class)]
#[CoversClass(ApiService::class)]
final class ServiceTokenTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string PERMISSIONS = '/v1/permissions';
    private const string ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    public function testAServiceCallsWithoutAUser(): void
    {
        $client = self::createClient();

        $catalog = self::call($client, 'GET', self::PERMISSIONS, self::serviceToken());

        self::assertResponseIsSuccessful();
        self::assertNotSame([], $catalog);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'for another audience' => [self::serviceToken(['aud' => 'another-api'])];
        yield 'of a client that names no service' => [self::serviceToken(['aud' => 'service-unknown', 'azp' => 'service-unknown'])];
        yield 'signed with a key the provider does not publish' => [StubOidcProvider::accessTokenOfAnotherKey('service', ['aud' => 'service-audit', 'azp' => 'service-audit'])];
    }

    #[DataProvider('refusedTokens')]
    public function testAnyOtherTokenOfAServiceIsRefused(string $token): void
    {
        $problem = self::call(self::createClient(), 'GET', self::PERMISSIONS, $token);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $problem['type'] ?? null);
    }

    public function testATenantRefusesAServiceAndItsAuditLogNamesTheService(): void
    {
        $client = self::createClient();
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());

        $problem = self::call($client, 'GET', '/v1/tenants/' . $tenant, self::serviceToken());

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame([AccessAuditEmitter::ACCESS_DENIED], array_column(TenancyRows::eventsOfService('audit', $tenant), 'type'));

        $problem = self::call($client, 'POST', '/v1/tenants/' . $tenant . '/me/session', self::serviceToken());

        self::assertSame([403, 'tenant-access-revoked'], [$client->getResponse()->getStatusCode(), $problem['type'] ?? null]);
        self::assertNotContains(OutboxTenantSwitchAudit::TYPE, array_column(TenancyRows::eventsOfService('audit', $tenant), 'type'));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>|null, string}>
     */
    public static function routesOfUsers(): iterable
    {
        yield 'the user' => ['GET', '/v1/me', null, 'not-a-user'];
        yield 'the login hook' => ['POST', '/v1/me/session', null, 'not-a-user'];
        yield 'the renewal of a session' => ['PUT', '/v1/me/session', null, 'not-a-user'];
        yield 'the logout' => ['DELETE', '/v1/me/session', null, 'not-a-user'];
        yield 'the tenants of the user' => ['GET', '/v1/me/tenants', null, 'not-a-user'];
        yield 'the sign-up' => ['POST', '/v1/me/sign-up', null, 'not-a-user'];
        yield 'leaving a tenant' => ['DELETE', '/v1/me/tenants/' . self::ID, null, 'not-a-user'];
        yield 'redeeming the bootstrap token' => ['POST', '/v1/me/redeem-bootstrap-token', ['token' => str_repeat('a', 64)], 'not-a-user'];
        yield 'an organization' => ['POST', '/v1/organizations', ['name' => 'Riverside Allotments'], 'not-a-user'];
        yield 'a tenant' => ['POST', '/v1/organizations/' . self::ID . '/tenants', ['name' => 'North plots'], 'permission-denied'];
        yield 'an admin of an organization' => ['PUT', '/v1/organizations/' . self::ID . '/admins/2b1d7f4e-0c3a-5e5b-9f6d-8a7c6b5e4d3f', null, 'permission-denied'];
    }

    /**
     * @param array<string, mixed>|null $json
     */
    #[DataProvider('routesOfUsers')]
    public function testAServiceIsForbiddenWhatOnlyAUserHasOrAPermissionGuards(string $method, string $uri, ?array $json, string $type): void
    {
        $client = self::createClient();

        $problem = self::call($client, $method, $uri, self::serviceToken(), $json);

        self::assertSame([403, $type], [$client->getResponse()->getStatusCode(), $problem['type'] ?? null], (string) $client->getResponse()->getContent());
    }

    public function testAServiceNeitherSeesNorAcceptsAnOpenInvitation(): void
    {
        $client = self::createClient();
        $owner = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $token = InvitationToken::generate();
        StoredTenants::addInvitation(self::getContainer(), $tenant, $owner, 'jo@example.com', $token);

        foreach (['/v1/me/preview-invitation', '/v1/me/accept-invitation'] as $uri) {
            $problem = self::call($client, 'POST', $uri, self::serviceToken(), ['token' => $token->reveal()]);

            self::assertSame([403, 'not-a-user'], [$client->getResponse()->getStatusCode(), $problem['type'] ?? null], $uri);
        }
        self::assertSame(['pending'], array_column(TenancyRows::invitationsOf($tenant), 'status'));
        self::assertSame([], TenancyRows::eventsOfService('audit', $tenant));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function serviceToken(array $claims = []): string
    {
        return StubOidcProvider::accessToken(new Ulid()->toRfc4122(), [...['aud' => 'service-audit', 'azp' => 'service-audit'], ...$claims]);
    }
}

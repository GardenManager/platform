<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Policy\LastAdminPolicy;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GrantOrganizationAdminProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RevokeOrganizationAdminProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * PUT and DELETE /v1/organizations/{organizationId}/admins/{userId} against the OpenFGA of the test run: an admin of an
 * organization administers every tenant of it without a membership, through the membership gate, until the admin is
 * revoked.
 */
#[CoversClass(GrantOrganizationAdminProcessor::class)]
#[CoversClass(RevokeOrganizationAdminProcessor::class)]
#[CoversClass(GrantOrganizationAdminCommandHandler::class)]
#[CoversClass(RevokeOrganizationAdminCommandHandler::class)]
#[CoversClass(LastAdminPolicy::class)]
final class OrganizationAdminApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $alice;
    private string $bob;
    private string $organizationId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->alice = self::user();
        $this->bob = self::user();
        self::startSession($this->client, $this->alice);
        self::startSession($this->client, $this->bob);
        $organization = self::createOrganization($this->client, $this->alice);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);
        $this->organizationId = $organization['id'];
    }

    public function testAnAdminWithoutAMembershipManagesTheMembersOfEveryTenantOfTheOrganizationUntilRevoked(): void
    {
        $tenants = [$this->tenant(), $this->tenant()];

        $this->grant($this->bob, by: $this->alice);
        self::assertResponseStatusCodeSame(204);
        foreach ($tenants as $tenant) {
            self::call($this->client, 'POST', self::members($tenant), $this->bob);

            self::assertResponseStatusCodeSame(204);
            self::assertSame([self::check($tenant, 'can_view_tenant', $this->bob), self::check($tenant, 'can_manage_members', $this->bob)], array_column(self::openFgaChecks(), 'check'));
            self::assertSame([self::principalOf($this->alice)], array_column(TenancyRows::membershipsOf(Ulid::fromString($tenant)->toRfc4122()), 'user_id'), 'Bob holds no membership.');
        }

        $this->revoke($this->bob, by: $this->alice);
        self::assertResponseStatusCodeSame(204);
        $problem = self::call($this->client, 'POST', self::members($tenants[0]), $this->bob);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame(
            [['check' => self::check($tenants[0], 'can_view_tenant', $this->bob), 'consistency' => 'HIGHER_CONSISTENCY']],
            self::openFgaChecks(),
            'The revocation names bob, whose next check reads the datastore and is denied.',
        );
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . self::principalOf($this->bob), 'can_manage_members', 'tenant:' . $tenants[0]));
    }

    public function testAGrantAddsTheAdminOnceAndARevocationRemovesItWithTheirTuplesAndEvents(): void
    {
        $bob = 'user:' . self::principalOf($this->bob);
        $organization = 'organization:' . $this->organizationId;
        $openFga = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $openFga);

        $this->grant($this->bob, by: $this->alice);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $openFga->write(deletes: [new TupleKey($bob, 'admin', $organization)]);
        $this->grant($this->bob, by: $this->alice);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([self::principalOf($this->alice), self::principalOf($this->bob)], TenancyRows::adminsOf($this->organizationRow()));
        self::assertTrue(TupleReads::holds(self::getContainer(), $bob, 'admin', $organization), 'The repeated grant wrote the access that was missing.');
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED], array_column(TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->alice), 'identity.events.v1'), 'type'));
        self::assertContains(['check' => self::check($this->organizationId, 'can_manage_admins', $this->alice, 'organization'), 'consistency' => 'HIGHER_CONSISTENCY'], self::openFgaChecks());

        $this->revoke($this->bob, by: $this->alice);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([self::principalOf($this->alice)], TenancyRows::adminsOf($this->organizationRow()));
        self::assertFalse(TupleReads::holds(self::getContainer(), $bob, 'admin', $organization));
        $events = TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->alice), 'identity.events.v1');
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED, OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED], array_column($events, 'type'));
        self::assertSame([1, 1, 2], array_column($events, 'aggregate_version'));
        self::assertCount(1, array_unique(array_slice(array_column($events, 'aggregateid'), 1)), 'Both events are of the one organization admin.');
    }

    public function testAnAdminRevokesTheirOwnAdminWhileAnotherAdminRemainsAndKeepsTheTenantTheyOwn(): void
    {
        $tenant = $this->tenant();
        $this->grant($this->bob, by: $this->alice);

        $this->revoke($this->alice, by: $this->alice);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([self::principalOf($this->bob)], TenancyRows::adminsOf($this->organizationRow()));
        self::assertSame(['tenantId' => $tenant], self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $tenant), $this->alice));
    }

    public function testTheLastAdminIsAConflictProblemAndStays(): void
    {
        $problem = $this->revoke($this->alice, by: $this->alice);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['organization-last-admin', 'Last admin of the organization'], [$problem['type'] ?? null, $problem['title'] ?? null]);
        self::assertSame([self::principalOf($this->alice)], TenancyRows::adminsOf($this->organizationRow()));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . self::principalOf($this->alice), 'admin', 'organization:' . $this->organizationId));
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED], array_column(TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->alice), 'identity.events.v1'), 'type'));
    }

    public function testRevokingAUserWhoIsNoAdminIsANotFoundProblem(): void
    {
        $problem = $this->revoke($this->bob, by: $this->alice);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('organization-admin-not-found', $problem['type'] ?? null);
    }

    public function testGrantingAUserWithoutAUserRecordIsANotFoundProblemAndChangesNothing(): void
    {
        $problem = $this->grant(self::user(), by: $this->alice);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame([self::principalOf($this->alice)], TenancyRows::adminsOf($this->organizationRow()));
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED], array_column(TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->alice), 'identity.events.v1'), 'type'));
    }

    public function testAUserWhoIsNoAdminGetsAPermissionProblemForBoth(): void
    {
        foreach (['PUT' => $this->grant(...), 'DELETE' => $this->revoke(...)] as $method => $request) {
            $problem = $request($this->alice, by: $this->bob);

            self::assertResponseStatusCodeSame(403, $method);
            self::assertSame('permission-denied', $problem['type'] ?? null, $method);
        }
        self::assertSame([self::principalOf($this->alice)], TenancyRows::adminsOf($this->organizationRow()));
    }

    public function testAUserIdThatIsNoUuidIsNotFound(): void
    {
        self::call($this->client, 'PUT', sprintf('/v1/organizations/%s/admins/not-a-uuid', $this->organizationId), $this->alice);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function grant(string $user, string $by): array
    {
        return self::call($this->client, 'PUT', self::admin($this->organizationId, $user), $by);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function revoke(string $user, string $by): array
    {
        return self::call($this->client, 'DELETE', self::admin($this->organizationId, $user), $by);
    }

    private function tenant(): string
    {
        $tenant = self::createTenant($this->client, $this->alice, $this->organizationId);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($tenant['id'] ?? null);

        return $tenant['id'];
    }

    private function organizationRow(): string
    {
        return Ulid::fromString($this->organizationId)->toRfc4122();
    }

    private static function admin(string $organizationId, string $token): string
    {
        return sprintf('/v1/organizations/%s/admins/%s', $organizationId, self::principalOf($token));
    }

    private static function members(string $tenant): string
    {
        return sprintf('/v1/tenants/%s/authorization-probe/members', $tenant);
    }

    private static function check(string $object, string $relation, string $token, string $type = 'tenant'): string
    {
        return sprintf('%s:%s#%s@user:%s', $type, $object, $relation, self::principalOf($token));
    }

    private static function principalOf(string $token): string
    {
        return AuthorizationTuples::principalOf($token)->toRfc4122();
    }

    /**
     * An access token of a new user with a verified email, who may create organizations.
     */
    private static function user(): string
    {
        return StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]);
    }
}

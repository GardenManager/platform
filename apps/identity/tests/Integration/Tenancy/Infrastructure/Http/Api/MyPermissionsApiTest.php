<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Query\GetMyPermissionsQueryHandler;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenantPermissions;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MyPermissionsProvider;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/tenants/{tenantId}/me/permissions against the OpenFGA of the test run, with access tokens of the stub
 * provider.
 */
#[CoversClass(MyPermissionsProvider::class)]
#[CoversClass(GetMyPermissionsQueryHandler::class)]
#[CoversClass(OpenFgaTenantPermissions::class)]
final class MyPermissionsApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Uuid $principal;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $this->principal = AuthorizationTuples::principalOf($this->token);
    }

    public function testAnOwnerHoldsEveryPermissionOfTheCatalogButTheDeletionInOneBatchCheckBehindTheGate(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);

        $permissions = self::call($this->client, 'GET', self::permissions($tenant), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['permissions' => array_values(array_diff(TenantPermissionCatalog::PERMISSIONS, ['can_delete_tenant']))], $permissions);
        self::assertSame([self::check($tenant, 'can_view_tenant', $this->principal)], array_column(self::openFgaChecks(), 'check'));
        self::assertSame(
            [[
                'checks' => array_map(fn(string $permission): string => self::check($tenant, $permission, $this->principal), array_slice(TenantPermissionCatalog::PERMISSIONS, 1)),
                'consistency' => 'MINIMIZE_LATENCY',
            ]],
            self::openFgaBatchChecks(),
            'The gate answered can_view_tenant, with higher consistency as the first check in the tenant; one BatchCheck asks the rest.',
        );
    }

    public function testAPlainMemberHoldsOnlyTheViewOfTheTenant(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        StoredTenants::addMember(self::getContainer(), $tenant, $this->principal);

        self::assertSame(['permissions' => ['can_view_tenant']], self::call($this->client, 'GET', self::permissions($tenant), $this->token));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, self::openFgaBatchChecks());
    }

    public function testAMemberHoldsWhatARoleOfTheTenantGrantsItsAssignees(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        StoredTenants::addMember(self::getContainer(), $tenant, $this->principal);
        $role = new Ulid();
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write([
            TenancyTuples::rolePermission($tenant, RolePermission::ViewAuditLog, $tenant, $role),
            new TupleKey((string) Principal::user($this->principal), 'assignee', sprintf('role:%s/%s', $tenant, $role)),
        ]);

        self::assertSame(['permissions' => ['can_view_tenant', 'can_view_audit_log']], self::call($this->client, 'GET', self::permissions($tenant), $this->token));
    }

    public function testAnAdminOfTheOrganizationWithoutAMembershipHoldsEveryPermission(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        $organization = new Ulid();
        AuthorizationTuples::tenantOf(self::getContainer(), $tenant, $organization);
        AuthorizationTuples::organizationAdmin(self::getContainer(), $organization, $this->principal);

        self::assertSame(['permissions' => TenantPermissionCatalog::PERMISSIONS], self::call($this->client, 'GET', self::permissions($tenant), $this->token));
    }

    public function testANonMemberGetsTheProblemOfTheMembershipGateWithoutABatchCheck(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());

        $problem = self::call($this->client, 'GET', self::permissions($tenant), $this->token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame([], self::openFgaBatchChecks());
    }

    public function testEveryRequestAsksOneBatchCheck(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->principal);
        $this->client->disableReboot();

        foreach ([1, 2, 3] as $requests) {
            self::call($this->client, 'GET', self::permissions($tenant), $this->token);
            self::assertResponseStatusCodeSame(200);
            self::assertCount($requests, self::openFgaBatchChecks());
        }
    }

    private static function permissions(Ulid $tenant): string
    {
        return sprintf('/v1/tenants/%s/me/permissions', $tenant);
    }

    private static function check(Ulid $tenant, string $permission, Uuid $principal): string
    {
        return sprintf('tenant:%s#%s@user:%s', $tenant, $permission, $principal->toRfc4122());
    }
}

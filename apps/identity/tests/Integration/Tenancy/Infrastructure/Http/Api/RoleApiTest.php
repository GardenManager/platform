<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Query\GetRoleQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRolePermissionsQueryHandler;
use GardenManager\Identity\Tenancy\Application\Query\ListRolesQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaRoleAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\ChangeRoleProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateRoleProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\DeleteRoleProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MyTenantsResource;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RolePermissionsProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RoleProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RolesProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RolesResource;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The roles of a tenant through the API, against the OpenFGA of the test run and the test database, with access tokens
 * of the stub provider: the owner of a new tenant manages its roles.
 */
#[CoversClass(RolesProvider::class)]
#[CoversClass(RoleProvider::class)]
#[CoversClass(RolePermissionsProvider::class)]
#[CoversClass(CreateRoleProcessor::class)]
#[CoversClass(ChangeRoleProcessor::class)]
#[CoversClass(DeleteRoleProcessor::class)]
#[CoversClass(ListRolesQueryHandler::class)]
#[CoversClass(GetRoleQueryHandler::class)]
#[CoversClass(ListRolePermissionsQueryHandler::class)]
#[CoversClass(OpenFgaRoleAccess::class)]
final class RoleApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    /** The time OpenFGA keeps the answer of a Check in its caches, in seconds. */
    private const int CACHE_WINDOW = 10;

    private const array ADMINISTRATOR = ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    private KernelBrowser $client;
    private string $token;
    private Ulid $tenant;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->token);
        $this->tenant = $this->newTenant();
    }

    public function testANewTenantHasTheDefaultRolesAndTheirTuples(): void
    {
        $page = self::call($this->client, 'GET', $this->roles(), $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        ['administrator' => $administrator, 'auditor' => $auditor] = TenancyRows::defaultRolesOf($this->tenant);
        self::assertSame([
            'items' => [
                ['id' => $administrator, 'tenantId' => (string) $this->tenant, 'name' => null, 'defaultRole' => 'administrator', 'permissions' => self::ADMINISTRATOR],
                ['id' => $auditor, 'tenantId' => (string) $this->tenant, 'name' => null, 'defaultRole' => 'auditor', 'permissions' => ['can_view_audit_log']],
            ],
            'next' => null,
            'previous' => null,
        ], $page);
        self::assertSame([
            ...$this->grants($administrator, self::ADMINISTRATOR),
            ...$this->grants($auditor, ['can_view_audit_log']),
        ], [...$this->grantsTo($administrator), ...$this->grantsTo($auditor)]);
        self::assertSame([$this->ofTenant($administrator)], TupleReads::of(self::getContainer(), $this->object($administrator)));
        self::assertSame([$this->ofTenant($auditor)], TupleReads::of(self::getContainer(), $this->object($auditor)));
        self::assertCount(5, array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant), static fn(string $tuple): bool => str_contains($tuple, '@role:')), 'The default roles hold nothing else.');
    }

    public function testCreatesARoleThatIsReadListedAndGranted(): void
    {
        $role = self::call($this->client, 'POST', $this->roles(), $this->token, ['name' => ' Volunteers ', 'permissions' => ['can_view_audit_log', 'can_manage_members']]);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($role['id'] ?? null);
        self::assertResponseHeaderSame('Location', $this->roles($role['id']));
        self::assertSame(['id' => $role['id'], 'tenantId' => (string) $this->tenant, 'name' => 'Volunteers', 'defaultRole' => null, 'permissions' => ['can_manage_members', 'can_view_audit_log']], $role);
        self::assertSame($role, self::call($this->client, 'GET', $this->roles($role['id']), $this->token));
        $items = self::call($this->client, 'GET', $this->roles(), $this->token)['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame($role, $items[2] ?? null);
        self::assertSame($this->grants($role['id'], ['can_manage_members', 'can_view_audit_log']), $this->grantsTo($role['id']));
        self::assertSame([$this->ofTenant($role['id'])], TupleReads::of(self::getContainer(), $this->object($role['id'])));
    }

    /**
     * @param array<string, mixed> $role
     * @param list<string>         $violations
     */
    #[TestWith([['name' => 'Volunteers', 'permissions' => ['can_manage_members', 'can_prune_plots']], ['permissions[1]']], 'a permission that the model does not define')]
    #[TestWith([['name' => 'Volunteers', 'permissions' => ['can_manage_tenant']], ['permissions[0]']], 'a permission of the tenant that no role may hold')]
    #[TestWith([['name' => 'Volunteers', 'permissions' => ['can_create_tenant', 1]], ['permissions[0]', 'permissions[1]']], 'a permission of an organization and no text')]
    #[TestWith([['name' => 'Volunteers', 'permissions' => ['can_manage_roles', 'can_manage_roles']], ['permissions']], 'a permission twice')]
    #[TestWith([['name' => 'Volunteers', 'permissions' => ['can_manage_roles', null]], ['permissions[1]']], 'null in place of a permission')]
    #[TestWith([['name' => ' ', 'permissions' => []], ['name']], 'a blank name')]
    #[TestWith([['name' => "\u{A0}\u{200B}", 'permissions' => []], ['name']], 'a name that shows nothing')]
    #[TestWith([['name' => "Volun\0teers", 'permissions' => []], ['name']], 'a name with a NUL')]
    #[TestWith([['name' => "Volun\nteers", 'permissions' => []], ['name']], 'a name of two lines')]
    #[TestWith([[], ['name']], 'no name')]
    public function testAPermissionOutsideTheCatalogOrABadNameIsAValidationProblemAndWritesNothing(array $role, array $violations): void
    {
        $before = TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant);

        $problem = self::call($this->client, 'POST', $this->roles(), $this->token, $role);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame($violations, array_column($problem['violations'], 'propertyPath'));
        self::assertCount(2, TenancyRows::rolesOf($this->tenant->toRfc4122()));
        self::assertSame($before, TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
    }

    /**
     * @param array<string, mixed> $change
     * @param list<string>         $violations
     */
    #[TestWith([['permissions' => ['can_manage_tenant']], ['permissions[0]']], 'a permission that no role may hold')]
    #[TestWith([['permissions' => [null]], ['permissions[0]']], 'null in place of a permission')]
    #[TestWith([['name' => "Volun\0teers"], ['name']], 'a name with a NUL')]
    #[TestWith([['name' => ' ', 'permissions' => []], ['name']], 'a blank name')]
    public function testAChangeToAPermissionOutsideTheCatalogOrABadNameLeavesTheRole(array $change, array $violations): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members']);

        $problem = self::patch($this->client, $this->roles($role), $this->token, $change);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame($violations, array_column($problem['violations'], 'propertyPath'));
        self::assertSame($this->grants($role, ['can_manage_members']), $this->grantsTo($role));
        $unchanged = self::call($this->client, 'GET', $this->roles($role), $this->token);
        self::assertSame(['Volunteers', ['can_manage_members']], [$unchanged['name'] ?? null, $unchanged['permissions'] ?? null]);
    }

    public function testChangesTheNameAndThePermissionsOfARoleAndKeepsWhatThePatchLeavesOut(): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members', 'can_manage_groups']);

        $changed = self::patch($this->client, $this->roles($role), $this->token, ['permissions' => ['can_view_audit_log', 'can_manage_groups']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $role, 'tenantId' => (string) $this->tenant, 'name' => 'Volunteers', 'defaultRole' => null, 'permissions' => ['can_manage_groups', 'can_view_audit_log']], $changed);
        self::assertSame($this->grants($role, ['can_manage_groups', 'can_view_audit_log']), $this->grantsTo($role));

        $renamed = self::patch($this->client, $this->roles($role), $this->token, ['name' => 'Helpers'], '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"3"');
        self::assertSame(['Helpers', ['can_manage_groups', 'can_view_audit_log']], [$renamed['name'] ?? null, $renamed['permissions'] ?? null]);
        foreach ([[], ['name' => null, 'permissions' => null]] as $nothing) {
            self::assertSame($renamed, self::patch($this->client, $this->roles($role), $this->token, $nothing, '"3"'));
            self::assertResponseStatusCodeSame(200);
        }
        foreach ([[null, 428, 'if-match-missing'], ['"2"', 412, 'version-stale']] as [$etag, $status, $type]) {
            self::assertSame($type, self::patch($this->client, $this->roles($role), $this->token, ['name' => 'Lost', 'permissions' => []], $etag)['type'] ?? null);
            self::assertResponseStatusCodeSame($status);
        }
        self::assertSame([3, 'Helpers'], [TenancyRows::rolesOf($this->tenant->toRfc4122())[2]['version'] ?? null, TenancyRows::rolesOf($this->tenant->toRfc4122())[2]['name'] ?? null]);
        self::assertSame($this->grants($role, ['can_manage_groups', 'can_view_audit_log']), $this->grantsTo($role));
        self::assertSame([$this->ofTenant($role)], TupleReads::of(self::getContainer(), $this->object($role)));
    }

    public function testTwoRolesOfATenantHaveNoNameInCommon(): void
    {
        $this->createRole('Volunteers', []);
        $helpers = $this->createRole('Helpers', []);

        $created = self::call($this->client, 'POST', $this->roles(), $this->token, ['name' => 'Volunteers']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('role-name-taken', $created['type'] ?? null);
        $renamed = self::patch($this->client, $this->roles($helpers), $this->token, ['name' => 'Volunteers']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('role-name-taken', $renamed['type'] ?? null);

        self::assertSame([null, null, 'Volunteers', 'Helpers'], array_column(TenancyRows::rolesOf($this->tenant->toRfc4122()), 'name'));
    }

    public function testADefaultRoleIsLocked(): void
    {
        $auditor = TenancyRows::defaultRolesOf($this->tenant)['auditor'];

        $changed = self::patch($this->client, $this->roles($auditor), $this->token, ['permissions' => ['can_manage_roles']]);
        self::assertResponseStatusCodeSame(409);
        $deleted = self::call($this->client, 'DELETE', $this->roles($auditor) . '?confirm=true', $this->token);
        self::assertResponseStatusCodeSame(409);

        self::assertSame(['role-locked', 'role-locked'], [$changed['type'] ?? null, $deleted['type'] ?? null]);
        self::assertSame($this->grants($auditor, ['can_view_audit_log']), $this->grantsTo($auditor));
    }

    public function testARoleOfAnotherTenantIsNotFoundAndNoTupleIsWritten(): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members']);
        $other = $this->newTenant();
        $before = [TupleReads::of(self::getContainer(), 'tenant:' . $other), TupleReads::of(self::getContainer(), $this->object($role)), $this->grantsTo($role)];
        $foreign = sprintf('/v1/tenants/%s/roles/%s', $other, $role);

        $problems = [];
        foreach ([
            fn(): array => self::call($this->client, 'GET', $foreign, $this->token),
            fn(): array => self::patch($this->client, $foreign, $this->token, ['permissions' => ['can_manage_roles']]),
            fn(): array => self::call($this->client, 'DELETE', $foreign . '?confirm=true', $this->token),
        ] as $request) {
            $problems[] = $request()['type'] ?? null;
            self::assertResponseStatusCodeSame(404);
        }

        self::assertSame(['role-not-found', 'role-not-found', 'role-not-found'], $problems);
        self::assertSame($before, [TupleReads::of(self::getContainer(), 'tenant:' . $other), TupleReads::of(self::getContainer(), $this->object($role)), $this->grantsTo($role)]);
        self::assertCount(3, TenancyRows::rolesOf($this->tenant->toRfc4122()));
    }

    public function testDeletingARoleRemovesEveryTupleOfIt(): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members', 'can_view_audit_log']);

        self::call($this->client, 'DELETE', $this->roles($role), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([[], []], [TupleReads::of(self::getContainer(), $this->object($role)), $this->grantsTo($role)]);
        self::assertCount(2, TenancyRows::rolesOf($this->tenant->toRfc4122()));
        self::call($this->client, 'GET', $this->roles($role), $this->token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testARoleThatIsAssignedToSomeoneIsDeletedWithItsAssignmentsOnlyOnceTheRequestConfirmsIt(): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members', 'can_view_audit_log']);
        [$assignee, $assigneeId] = $this->member();
        foreach ([$assigneeId, StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners')] as $assigned) {
            StoredTenants::assignRole(self::getContainer(), $this->tenant, Ulid::fromString($role), $assigned);
            AuthorizationTuples::assignee(self::getContainer(), $this->tenant, Ulid::fromString($role), $assigned);
        }
        self::assertContains('can_view_audit_log', $this->permissionsOf($assignee));

        foreach (['', '?confirm=false'] as $unconfirmed) {
            $problem = self::call($this->client, 'DELETE', $this->roles($role) . $unconfirmed, $this->token);
            self::assertResponseStatusCodeSame(409);
            self::assertSame('role-in-use', $problem['type'] ?? null);
            self::assertSame(sprintf('Role %s is assigned to 1 user(s) and 1 group(s), who would lose its permissions; confirm=true deletes it with its assignments.', $role), $problem['detail'] ?? null);
        }
        self::assertCount(3, TupleReads::of(self::getContainer(), $this->object($role)));
        self::assertSame($this->grants($role, ['can_manage_members', 'can_view_audit_log']), $this->grantsTo($role));

        self::call($this->client, 'DELETE', $this->roles($role) . '?confirm=true', $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([[], []], [TupleReads::of(self::getContainer(), $this->object($role)), $this->grantsTo($role)]);
        self::assertSame(['can_view_tenant'], $this->permissionsOf($assignee), 'A user the role was assigned to directly loses its permissions at the next request.');
    }

    public function testAConfirmationThatIsNeitherTrueNorFalseIsAValidationProblem(): void
    {
        $role = $this->createRole('Volunteers', []);

        $problem = self::call($this->client, 'DELETE', $this->roles($role) . '?confirm=yes', $this->token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertCount(3, TenancyRows::rolesOf($this->tenant->toRfc4122()));
    }

    public function testAPermissionThatARoleLosesIsLostByItsAssigneesWithinTheCacheWindow(): void
    {
        $role = $this->createRole('Role managers', ['can_manage_roles']);
        [$assignee, $assigneeId] = $this->member();
        AuthorizationTuples::assignee(self::getContainer(), $this->tenant, Ulid::fromString($role), $assigneeId);
        for ($request = 0; $request < 2; ++$request) {
            self::call($this->client, 'GET', $this->roles(), $assignee);
            self::assertResponseStatusCodeSame(200, 'The second check is one of the cache.');
        }

        self::patch($this->client, $this->roles($role), $this->token, ['permissions' => []]);
        self::assertResponseStatusCodeSame(200);
        $revoked = microtime(true);
        do {
            $answer = self::call($this->client, 'GET', $this->roles(), $assignee);
            $refused = 403 === $this->client->getResponse()->getStatusCode();
            if (!$refused) {
                usleep(250_000);
            }
        } while (!$refused && microtime(true) - $revoked < self::CACHE_WINDOW + 1);

        self::assertTrue($refused, sprintf('The assignee is refused within %d s.', self::CACHE_WINDOW));
        self::assertLessThanOrEqual(self::CACHE_WINDOW, microtime(true) - $revoked);
        self::assertSame('permission-denied', $answer['type'] ?? null);
    }

    public function testAnAssigneeWhoTakesThePermissionFromTheirOwnRoleGetsTheAnswerAndIsRefusedAtTheNextRequest(): void
    {
        $role = $this->createRole('Role managers', ['can_manage_roles', 'can_view_audit_log']);
        [$assignee, $assigneeId] = $this->member();
        AuthorizationTuples::assignee(self::getContainer(), $this->tenant, Ulid::fromString($role), $assigneeId);
        self::call($this->client, 'GET', $this->roles(), $assignee);
        self::assertResponseStatusCodeSame(200);

        $changed = self::patch($this->client, $this->roles($role), $assignee, ['permissions' => ['can_view_audit_log']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['can_view_audit_log'], $changed['permissions'] ?? null);
        self::assertSame('permission-denied', self::call($this->client, 'GET', $this->roles(), $assignee)['type'] ?? null);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($this->grants($role, ['can_view_audit_log']), $this->grantsTo($role));
    }

    public function testAMemberWithoutThePermissionNeitherReadsNorChangesTheRoles(): void
    {
        $role = $this->createRole('Volunteers', ['can_manage_members']);
        [$member] = $this->member();

        foreach ([
            fn(): array => self::call($this->client, 'GET', $this->roles(), $member),
            fn(): array => self::call($this->client, 'GET', $this->roles($role), $member),
            fn(): array => self::call($this->client, 'POST', $this->roles(), $member, ['name' => 'Intruders']),
            fn(): array => self::patch($this->client, $this->roles($role), $member, ['permissions' => []]),
            fn(): array => self::call($this->client, 'DELETE', $this->roles($role), $member),
        ] as $request) {
            self::assertSame('permission-denied', $request()['type'] ?? null);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertCount(3, TenancyRows::rolesOf($this->tenant->toRfc4122()));
        self::assertSame($this->grants($role, ['can_manage_members']), $this->grantsTo($role));
    }

    public function testTheCatalogNamesEachPermissionWithTheKeysOfItsTexts(): void
    {
        $catalog = self::call($this->client, 'GET', '/v1/permissions', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => array_map(static fn(string $permission): array => [
            'permission' => 'can_' . $permission,
            'labelKey' => sprintf('common.permission.%s.label', $permission),
            'descriptionKey' => sprintf('common.permission.%s.description', $permission),
        ], ['manage_members', 'manage_groups', 'manage_roles', 'view_audit_log'])], $catalog);
        self::assertSame(RolePermission::values(), array_column($catalog['permissions'], 'permission'));

        self::call($this->client, 'GET', '/v1/permissions');
        self::assertResponseStatusCodeSame(401);
    }

    public function testACursorThatTheListDidNotGiveIsRefusedOneOfTheListOfTenantsIncluded(): void
    {
        $auditor = Ulid::fromString(TenancyRows::defaultRolesOf($this->tenant)['auditor']);
        self::assertSame([], self::call($this->client, 'GET', $this->roles() . '?cursor=' . IdCursor::after(RolesResource::LIST, $auditor), $this->token)['items'] ?? null);
        self::assertResponseStatusCodeSame(200);

        foreach ([
            $this->roles() . '?cursor=nonsense',
            $this->roles() . '?cursor=' . IdCursor::after(MyTenantsResource::LIST, $auditor),
            '/v1/me/tenants?cursor=' . IdCursor::after(RolesResource::LIST, $auditor),
        ] as $list) {
            $problem = self::call($this->client, 'GET', $list, $this->token);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('cursor-invalid', $problem['type'] ?? null);
        }
    }

    private function newTenant(): Ulid
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);

        return Ulid::fromString($tenant['id']);
    }

    /**
     * @param list<string> $permissions
     */
    private function createRole(string $name, array $permissions): string
    {
        $role = self::call($this->client, 'POST', $this->roles(), $this->token, ['name' => $name, 'permissions' => $permissions]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($role['id'] ?? null);

        return $role['id'];
    }

    /**
     * @return array{string, Uuid} the access token of a new plain member of the tenant and its principal id
     */
    private function member(): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $principal = AuthorizationTuples::principalOf($token);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);

        return [$token, $principal];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function permissionsOf(string $token): array
    {
        $permissions = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/me/permissions', $this->tenant), $token)['permissions'] ?? null;
        self::assertIsArray($permissions);

        return $permissions;
    }

    private function roles(?string $role = null): string
    {
        return sprintf('/v1/tenants/%s/roles', $this->tenant) . (null === $role ? '' : '/' . $role);
    }

    private function object(string $role): string
    {
        return sprintf('role:%s/%s', $this->tenant, $role);
    }

    private function ofTenant(string $role): string
    {
        return sprintf('%s#tenant@tenant:%s', $this->object($role), $this->tenant);
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<string> the tuples that give the permissions to the assignees of the role, sorted
     */
    private function grants(string $role, array $permissions): array
    {
        sort($permissions);

        return array_map(fn(string $permission): string => sprintf('tenant:%s#%s@%s#assignee', $this->tenant, $permission, $this->object($role)), $permissions);
    }

    /**
     * @return list<string> the tuples of the tenant that name the assignees of the role, sorted
     */
    private function grantsTo(string $role): array
    {
        return array_values(array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant), fn(string $tuple): bool => str_ends_with($tuple, '@' . $this->object($role) . '#assignee')));
    }
}

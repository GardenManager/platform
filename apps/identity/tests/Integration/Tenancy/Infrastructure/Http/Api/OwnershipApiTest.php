<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommandHandler;
use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Application\Query\ListTenantOwnersQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\DemoteOwnerProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\OwnersProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\PromoteMemberProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\TransferOwnershipProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The owners of a tenant changed through the API, with their rows in identity_test and their tuples in the OpenFGA of the
 * test run.
 */
#[CoversClass(PromoteMemberCommandHandler::class)]
#[CoversClass(DemoteOwnerCommandHandler::class)]
#[CoversClass(TransferOwnershipCommandHandler::class)]
#[CoversClass(ListTenantOwnersQueryHandler::class)]
#[CoversClass(OwnershipChange::class)]
#[CoversClass(PromoteMemberProcessor::class)]
#[CoversClass(DemoteOwnerProcessor::class)]
#[CoversClass(TransferOwnershipProcessor::class)]
#[CoversClass(OwnersProvider::class)]
final class OwnershipApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const array OF_AN_OWNER = ['can_view_tenant', 'can_view_members', 'can_manage_tenant', 'can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$this->token, $this->owner] = $this->user('Jo Fields', 'jo@example.com');
        [, $founder] = $this->user();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, organizationId: StoredTenants::organization(self::getContainer(), $founder));
        self::startSession($this->client, $this->token);
    }

    public function testAMemberMadeAnOwnerManagesTheTenantAtTheirNextRequestAndTheFirstOwnerMayLeave(): void
    {
        [$sam, $samId] = $this->member();
        self::assertSame(['can_view_tenant'], $this->permissionsOf($sam));

        self::assertSame([], self::call($this->client, 'PUT', $this->owners($samId), $this->token));
        self::assertResponseStatusCodeSame(204);

        self::assertEqualsCanonicalizing(self::OF_AN_OWNER, $this->permissionsOf($sam));
        $this->rename($sam);
        self::assertResponseStatusCodeSame(200);
        self::call($this->client, 'DELETE', $this->members($this->owner), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$samId->toRfc4122() => 'owner'], $this->roles());
    }

    public function testAnOwnerMadeAMemberLosesThePermissionsAtTheirNextRequestAndKeepsTheirGroupsAndRoles(): void
    {
        [$sam, $samId] = $this->owner();
        $group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $samId);
        $role = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/roles', $this->tenant), $this->token, ['name' => 'Log readers', 'permissions' => [RolePermission::ViewAuditLog->value]])['id'] ?? null;
        self::assertIsString($role);
        self::call($this->client, 'PUT', sprintf('/v1/tenants/%s/roles/%s/members/%s', $this->tenant, $role, $samId->toRfc4122()), $this->token);
        self::assertEqualsCanonicalizing(self::OF_AN_OWNER, $this->permissionsOf($sam));

        self::assertSame([], self::call($this->client, 'DELETE', $this->owners($samId), $this->token));
        self::assertResponseStatusCodeSame(204);

        self::assertEqualsCanonicalizing(['can_view_tenant', 'can_view_audit_log'], $this->permissionsOf($sam));
        $this->rename($sam);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('permission-denied', self::call($this->client, 'PUT', $this->owners($samId), $sam)['type'] ?? null);
        self::assertSame([[$samId->toRfc4122()], [$samId->toRfc4122()]], [TenancyRows::groupMembersOf((string) $group), TenancyRows::assigneesOf(Ulid::fromString($role))]);
        $member = self::call($this->client, 'GET', $this->members($samId), $this->token);
        self::assertSame(['member', [['id' => (string) $group, 'name' => 'Pruners']]], [$member['role'] ?? null, $member['groups'] ?? null]);
    }

    public function testAnOwnerMayDemoteThemselvesWhileAnotherOneStaysAndTheLastOneNever(): void
    {
        [$sam] = $this->owner();
        self::call($this->client, 'DELETE', $this->owners($this->owner), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['can_view_tenant'], $this->permissionsOf($this->token));
        $before = [$this->roles(), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant)];
        $samId = AuthorizationTuples::principalOf($sam);

        foreach ([$sam, $this->organizationAdmin()] as $actor) {
            $tuples = TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant);
            $problem = self::call($this->client, 'DELETE', $this->owners($samId), $actor);

            self::assertResponseStatusCodeSame(409);
            self::assertSame('tenant-last-owner', $problem['type'] ?? null);
            self::assertSame($before, [$this->roles(), $tuples]);
            self::assertSame($tuples, TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
        }
        self::assertSame([], array_filter(TenancyRows::eventsOf($samId), static fn(array $event): bool => str_starts_with($event['type'], 'identity.membership')));
    }

    public function testAnAdminOfTheOrganizationReplacesTheOnlyOwnerWithoutAMembership(): void
    {
        [$sam, $samId] = $this->member();
        [, $kimId] = $this->member();
        $admin = $this->organizationAdmin();

        self::assertSame([], self::call($this->client, 'POST', $this->transfer(), $admin, ['fromUserId' => $this->owner->toRfc4122(), 'toUserId' => $samId->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);

        self::assertEqualsCanonicalizing(self::OF_AN_OWNER, $this->permissionsOf($sam));
        self::assertSame(['can_view_tenant'], $this->permissionsOf($this->token));
        self::assertSame([$this->owner->toRfc4122() => 'member', $samId->toRfc4122() => 'owner', $kimId->toRfc4122() => 'member'], $this->roles());
        self::call($this->client, 'PUT', $this->owners($kimId), $admin);
        self::assertResponseStatusCodeSame(204);
    }

    public function testARepeatedTransferWithItsKeyAnswersTheSameAndChangesNothing(): void
    {
        [, $samId] = $this->member();
        $key = Uuid::v4()->toRfc4122();

        foreach ([null, 'true'] as $replayed) {
            self::call($this->client, 'POST', $this->transfer(), $this->token, ['fromUserId' => $this->owner->toRfc4122(), 'toUserId' => $samId->toRfc4122()], ['Idempotency-Key' => $key]);
            if (null === $replayed) {
                self::assertResponseStatusCodeSame(204);
                StoredTenants::addOwner(self::getContainer(), $this->tenant, AuthorizationTuples::principalOf($this->user()[0]));
            }
        }
        self::assertResponseStatusCodeSame(204);
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertSame('owner', $this->roles()[$samId->toRfc4122()] ?? null);
    }

    public function testWhoManagesTheMembersThroughARoleChangesNoOwnerAndSeesNoList(): void
    {
        [$manager, $managerId] = $this->member();
        $role = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/roles', $this->tenant), $this->token, ['name' => 'Managers', 'permissions' => RolePermission::values()])['id'] ?? null;
        self::assertIsString($role);
        self::call($this->client, 'PUT', sprintf('/v1/tenants/%s/roles/%s/members/%s', $this->tenant, $role, $managerId->toRfc4122()), $this->token);
        $before = $this->roles();

        foreach ([
            ['GET', $this->owners(), null],
            ['PUT', $this->owners($managerId), null],
            ['DELETE', $this->owners($this->owner), null],
            ['POST', $this->transfer(), ['fromUserId' => $this->owner->toRfc4122(), 'toUserId' => $managerId->toRfc4122()]],
        ] as [$method, $uri, $json]) {
            self::assertSame('permission-denied', self::call($this->client, $method, $uri, $manager, $json)['type'] ?? null, $method);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame($before, $this->roles());
    }

    public function testATenantHasAtMostTenOwners(): void
    {
        for ($owners = 1; $owners < Membership::MAX_OWNERS; ++$owners) {
            StoredTenants::addOwner(self::getContainer(), $this->tenant, Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122()));
        }
        [, $samId] = $this->member();

        self::assertSame('tenant-owners-full', self::call($this->client, 'PUT', $this->owners($samId), $this->token)['type'] ?? null);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('member', $this->roles()[$samId->toRfc4122()] ?? null);

        self::call($this->client, 'POST', $this->transfer(), $this->token, ['fromUserId' => $this->owner->toRfc4122(), 'toUserId' => $samId->toRfc4122()]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testWhoIsNoMemberNoOwnerOrAnOwnerAlreadyIsAProblem(): void
    {
        [, $samId] = $this->member();
        $stranger = Uuid::v4();
        $transfer = fn(Uuid $from, Uuid $to): array => ['POST', $this->transfer(), ['fromUserId' => $from->toRfc4122(), 'toUserId' => $to->toRfc4122()]];

        foreach ([
            [404, 'membership-not-found', ['PUT', $this->owners($stranger), null]],
            [404, 'membership-not-found', ['DELETE', $this->owners($stranger), null]],
            [404, 'tenant-owner-not-found', ['DELETE', $this->owners($samId), null]],
            [404, 'membership-not-found', $transfer($this->owner, $stranger)],
            [404, 'tenant-owner-not-found', $transfer($samId, $this->owner)],
            [409, 'already-owner', $transfer($this->owner, $this->owner)],
        ] as [$status, $type, [$method, $uri, $json]]) {
            self::assertSame($type, self::call($this->client, $method, $uri, $this->token, $json)['type'] ?? null);
            self::assertResponseStatusCodeSame($status);
        }

        $problem = self::call($this->client, 'POST', $this->transfer(), $this->token, ['fromUserId' => 'jo', 'toUserId' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(['fromUserId', 'toUserId'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testTheOwnersAreListedWithTheirNamesInTheOrderTheyJoined(): void
    {
        $this->member('Sam Moss', 'sam@example.com');
        [, $kimId] = $this->owner('Kim Reed', 'kim@example.com');

        self::assertSame(['owners' => [
            ['userId' => $this->owner->toRfc4122(), 'displayName' => 'Jo Fields', 'email' => 'jo@example.com'],
            ['userId' => $kimId->toRfc4122(), 'displayName' => 'Kim Reed', 'email' => 'kim@example.com'],
        ]], self::call($this->client, 'GET', $this->owners(), $this->token));
    }

    private function owners(?Uuid $owner = null): string
    {
        return sprintf('/v1/tenants/%s/owners', $this->tenant) . (null === $owner ? '' : '/' . $owner->toRfc4122());
    }

    private function members(Uuid $member): string
    {
        return sprintf('/v1/tenants/%s/members/%s', $this->tenant, $member->toRfc4122());
    }

    private function transfer(): string
    {
        return sprintf('/v1/tenants/%s/transfer-ownership', $this->tenant);
    }

    private function rename(string $token): void
    {
        $this->client->request('PATCH', '/v1/tenants/' . $this->tenant, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/merge-patch+json',
            'HTTP_IF_MATCH' => '"1"',
        ], content: '{"name":"South plots"}');
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, string> the role of each member by the principal id, in the order they joined
     */
    private function roles(): array
    {
        return array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role', 'user_id');
    }

    /**
     * @phpstan-impure
     *
     * @return array<array-key, mixed>
     */
    private function permissionsOf(string $token): array
    {
        $permissions = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/me/permissions', $this->tenant), $token)['permissions'] ?? null;
        self::assertIsArray($permissions);

        return $permissions;
    }

    /**
     * @return array{string, Uuid} the access token and the principal id of a user with a record
     */
    private function user(?string $name = null, ?string $email = null): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), array_filter(['name' => $name, 'email' => $email], is_string(...)));
        self::startSession($this->client, $token);

        return [$token, AuthorizationTuples::principalOf($token)];
    }

    /**
     * @return array{string, Uuid}
     */
    private function member(?string $name = null, ?string $email = null): array
    {
        [$token, $principal] = $this->user($name, $email);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }

    /**
     * @return array{string, Uuid}
     */
    private function owner(?string $name = null, ?string $email = null): array
    {
        [$token, $principal] = $this->user($name, $email);
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }

    /**
     * @return string the access token of an admin of the organization of the tenant without a membership of it
     */
    private function organizationAdmin(): string
    {
        [$token, $principal] = $this->user();
        StoredTenants::addOrganizationAdmin(self::getContainer(), $this->tenant, $principal);

        return $token;
    }
}

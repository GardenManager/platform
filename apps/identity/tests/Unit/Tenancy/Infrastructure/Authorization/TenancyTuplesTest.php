<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\Authorization;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleOfAnotherTenant;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Authz\TupleKey;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(TenancyTuples::class)]
#[CoversClass(RoleOfAnotherTenant::class)]
final class TenancyTuplesTest extends TestCase
{
    private const string TENANT = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';
    private const string OTHER_TENANT = '01KCF8Y6K2V4N9R7T5W3X1Z0AC';
    private const string ROLE = '01KCF8Y6K2V4N9R7T5W3X1Z0AD';
    private const string ORGANIZATION = '01KCF8Y6K2V4N9R7T5W3X1Z0AE';
    private const string USER = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    public function testTheRowsOfTheTenancyModuleGrantTheTuplesOfTheModel(): void
    {
        $now = new DateTimeImmutable('2026-12-21 09:00:00+00:00');
        $organization = Organization::create(Ulid::fromString(self::ORGANIZATION), 'Riverside Allotments', $now);
        $tenant = Tenants::active(Ulid::fromString(self::TENANT), $organization, 'North plots', $now);
        $user = Uuid::fromString(self::USER);
        $group = Group::create($tenant, Ulid::fromString(self::ROLE), 'Pruners', '', $now);

        self::assertSame(
            [
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#organization@organization:01KCF8Y6K2V4N9R7T5W3X1Z0AE',
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#owner@user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#member@user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
                'organization:01KCF8Y6K2V4N9R7T5W3X1Z0AE#admin@user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
                'group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD#tenant@tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB',
                'group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD#member@user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
            ],
            array_map(static fn(Tenant|Membership|OrganizationAdmin|Group|GroupMember $row): string => TenancyTuples::of($row)->toString(), [
                $tenant,
                Membership::owner($tenant, Membership::newId(), $user, $now),
                Membership::member($tenant, Membership::newId(), $user, $now),
                OrganizationAdmin::first($organization, OrganizationAdmin::newId(), $user, $now),
                $group,
                $group->admit(GroupMember::newId(), Membership::member($tenant, Membership::newId(), $user, $now), GroupMemberOrigin::Manual, $now),
            ]),
        );
    }

    public function testTheBootstrapOfTheCellGrantsItsOperatorOnceItIsRedeemed(): void
    {
        $now = new DateTimeImmutable('2026-12-24 09:00:00+00:00');
        $namespace = Uuid::fromString('7d0c5a3e-9b1f-4c62-8e47-2a6f0d9b3c15');
        $cell = CellBootstrap::issue($namespace, 'hash', $now);
        try {
            TenancyTuples::of($cell);
            self::fail('A cell without an operator grants a tuple.');
        } catch (LogicException $refusal) {
            self::assertSame('The cell has no operator.', $refusal->getMessage());
        }

        $cell->redeem($namespace, 'hash', Uuid::fromString(self::USER), $now);

        self::assertSame('cell:7d0c5a3e-9b1f-4c62-8e47-2a6f0d9b3c15#operator@user:' . self::USER, TenancyTuples::of($cell)->toString());
    }

    public function testTheTuplesOfTheOtherRolesOfAMembershipAreThoseItsRowDoesNotGrant(): void
    {
        $now = new DateTimeImmutable('2026-12-23 22:00:00+00:00');
        $tenant = Tenants::active(Ulid::fromString(self::TENANT), Organization::create(Ulid::fromString(self::ORGANIZATION), 'Riverside Allotments', $now), 'North plots', $now);
        $user = Uuid::fromString(self::USER);
        $relations = static fn(Membership $membership): array => array_map(static fn(TupleKey $tuple): string => $tuple->toString(), TenancyTuples::ofOtherRoles($membership));

        self::assertSame([sprintf('tenant:%s#member@user:%s', self::TENANT, self::USER)], $relations(Membership::owner($tenant, Membership::newId(), $user, $now)));
        self::assertSame([sprintf('tenant:%s#owner@user:%s', self::TENANT, self::USER)], $relations(Membership::member($tenant, Membership::newId(), $user, $now)));
    }

    public function testAnAssignmentGrantsTheRoleToItsMemberOrToTheMembersOfItsGroup(): void
    {
        $now = new DateTimeImmutable('2026-12-23 16:00:00+00:00');
        $tenant = Tenants::active(Ulid::fromString(self::TENANT), Organization::create(Ulid::fromString(self::ORGANIZATION), 'Riverside Allotments', $now), 'North plots', $now);
        $role = Role::custom($tenant, Ulid::fromString(self::ROLE), 'Volunteers', [], $now);
        $group = Group::create($tenant, Ulid::fromString('01KCF8Y6K2V4N9R7T5W3X1Z0AF'), 'Pruners', '', $now);

        self::assertSame(
            [
                'role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD#assignee@user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe',
                'role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD#assignee@group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AF#member',
            ],
            array_map(
                static fn(Membership|Group $assignee): string => TenancyTuples::of(RoleAssignment::of($tenant, RoleAssignment::newId(), $role, $assignee, $now))->toString(),
                [Membership::member($tenant, Membership::newId(), Uuid::fromString(self::USER), $now), $group],
            ),
        );
    }

    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'organization', true])]
    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'owner', true])]
    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'member', true])]
    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'can_view_audit_log', true])]
    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'can_manage_tenant', false])]
    #[TestWith(['cell:7d0c5a3e-9b1f-4c62-8e47-2a6f0d9b3c15', 'operator', true])]
    #[TestWith(['cell:7d0c5a3e-9b1f-4c62-8e47-2a6f0d9b3c15', 'can_view_audit_log', false])]
    #[TestWith(['organization:01KCF8Y6K2V4N9R7T5W3X1Z0AE', 'admin', true])]
    #[TestWith(['organization:01KCF8Y6K2V4N9R7T5W3X1Z0AE', 'member', true])]
    #[TestWith(['role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD', 'assignee', true])]
    #[TestWith(['role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD', 'tenant', true])]
    #[TestWith(['group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD', 'member', true])]
    #[TestWith(['group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD', 'tenant', true])]
    #[TestWith(['garden:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'owner', false])]
    public function testIdentityOwnsTheRelationsItWrites(string $object, string $relation, bool $owned): void
    {
        self::assertSame($owned, TenancyTuples::isOwned(new TupleKey('user:' . self::USER, $relation, $object)));
    }

    public function testARoleGrantsItsTenantAndItsPermissionsToItsAssignees(): void
    {
        $now = new DateTimeImmutable('2026-12-21 09:00:00+00:00');
        $tenant = Tenants::active(Ulid::fromString(self::TENANT), Organization::create(Ulid::fromString(self::ORGANIZATION), 'Riverside Allotments', $now), 'North plots', $now);
        $tuples = static fn(Role $role): array => array_map(static fn(TupleKey $tuple): string => $tuple->toString(), TenancyTuples::ofRole($role));
        $role = 'role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD';

        self::assertSame(
            [
                $role . '#tenant@tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB',
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#can_manage_groups@' . $role . '#assignee',
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#can_view_audit_log@' . $role . '#assignee',
            ],
            $tuples(Role::custom($tenant, Ulid::fromString(self::ROLE), 'Volunteers', [RolePermission::ViewAuditLog, RolePermission::ManageGroups], $now)),
        );
        self::assertSame(
            [$role . '#tenant@tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#can_view_audit_log@' . $role . '#assignee'],
            $tuples(Role::default($tenant, Ulid::fromString(self::ROLE), DefaultRole::Auditor, $now)),
        );
    }

    public function testAPermissionOfATenantGoesToARoleOfThatTenant(): void
    {
        $tuple = TenancyTuples::rolePermission(Ulid::fromString(self::TENANT), RolePermission::ManageMembers, Ulid::fromString(self::TENANT), Ulid::fromString(self::ROLE));

        self::assertSame('tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#can_manage_members@role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/01KCF8Y6K2V4N9R7T5W3X1Z0AD#assignee', $tuple->toString());
    }

    public function testAPermissionOfATenantForARoleOfAnotherTenantIsRefused(): void
    {
        try {
            TenancyTuples::rolePermission(Ulid::fromString(self::TENANT), RolePermission::ManageMembers, Ulid::fromString(self::OTHER_TENANT), Ulid::fromString(self::ROLE));
            self::fail('A role of another tenant got a permission of the tenant.');
        } catch (RoleOfAnotherTenant $refused) {
            self::assertSame(['role-of-another-tenant', 'Role of another tenant', 422], [$refused->type(), $refused->title(), $refused->status()]);
            self::assertSame(
                'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB#can_manage_members@role:01KCF8Y6K2V4N9R7T5W3X1Z0AC/01KCF8Y6K2V4N9R7T5W3X1Z0AD#assignee grants access in a tenant to a role or group of another tenant.',
                $refused->getMessage(),
            );
        }
    }

    #[TestWith(['role:01KCF8Y6K2V4N9R7T5W3X1Z0AC/R1#assignee', 'can_view_audit_log', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB'])]
    #[TestWith(['tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB', 'tenant', 'role:01KCF8Y6K2V4N9R7T5W3X1Z0AC/R1'])]
    #[TestWith(['group:01KCF8Y6K2V4N9R7T5W3X1Z0AC/G1#member', 'assignee', 'role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/R1'])]
    #[TestWith(['user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'assignee', 'role:R1'])]
    #[TestWith(['user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'member', 'group:not-a-tenant/G1'])]
    public function testATupleThatNamesTwoTenantsOrARoleWithoutItsTenantIsRefused(string $user, string $relation, string $object): void
    {
        $this->expectException(RoleOfAnotherTenant::class);

        TenancyTuples::assertOneTenant(new TupleKey($user, $relation, $object));
    }

    #[TestWith(['role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/R1#assignee', 'can_manage_roles', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB'])]
    #[TestWith(['role:01kcf8y6k2v4n9r7t5w3x1z0ab/R1#assignee', 'can_manage_roles', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB'])]
    #[TestWith(['group:01KCF8Y6K2V4N9R7T5W3X1Z0AB/G1#member', 'assignee', 'role:01KCF8Y6K2V4N9R7T5W3X1Z0AB/R1'])]
    #[TestWith(['user:cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'owner', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB'])]
    #[TestWith(['organization:01KCF8Y6K2V4N9R7T5W3X1Z0AE', 'organization', 'tenant:01KCF8Y6K2V4N9R7T5W3X1Z0AB'])]
    public function testATupleOfOneTenantPasses(string $user, string $relation, string $object): void
    {
        $tuple = new TupleKey($user, $relation, $object);

        TenancyTuples::assertOneTenant($tuple);

        self::assertSame($object, $tuple->object);
    }
}

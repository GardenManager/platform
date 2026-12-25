<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\ActivateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\ActivateTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateDefaultRolesCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateDefaultRolesCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantOwnerCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantOwnerCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\FailTenantProvisioningCommand;
use GardenManager\Identity\Tenancy\Application\Command\FailTenantProvisioningCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\GrantTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\GrantTenantAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RemoveDefaultRolesCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveDefaultRolesCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RestartTenantProvisioningCommand;
use GardenManager\Identity\Tenancy\Application\Command\RestartTenantProvisioningCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RevokeTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeTenantAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\ProvisionedTenant;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotProvisioning;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantStatusTransitionNotAllowed;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedRoleAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenantProvisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The commands of the steps of the provisioning and of their compensation, each run once and once more.
 */
#[CoversClass(CreateTenantOwnerCommandHandler::class)]
#[CoversClass(GrantTenantAccessCommandHandler::class)]
#[CoversClass(CreateDefaultRolesCommandHandler::class)]
#[CoversClass(ActivateTenantCommandHandler::class)]
#[CoversClass(RemoveDefaultRolesCommandHandler::class)]
#[CoversClass(RevokeTenantAccessCommandHandler::class)]
#[CoversClass(FailTenantProvisioningCommandHandler::class)]
#[CoversClass(RestartTenantProvisioningCommandHandler::class)]
#[CoversClass(DefaultRoles::class)]
#[CoversClass(ProvisionedTenant::class)]
final class ProvisioningCommandHandlersTest extends TestCase
{
    private const string NOW = '2026-12-25 09:00:00+00:00';
    private const array PERMISSIONS = ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryRoleRepository $roles;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedRoleAccess $roleAccess;
    private RecordedPermissionAudit $audit;
    private RecordedTenantProvisioning $provisioning;
    private Uuid $founder;
    private Tenant $tenant;
    /** The run of the steps, by default the one of the tenant. */
    private ?Ulid $run = null;

    protected function setUp(): void
    {
        $this->memberships = new InMemoryMembershipRepository();
        $this->tenants = new InMemoryTenantRepository($this->memberships);
        $this->roles = new InMemoryRoleRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->roleAccess = new RecordedRoleAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->provisioning = new RecordedTenantProvisioning();
        $this->founder = Uuid::v4();
        $this->tenant = $this->tenant(TenantStatus::Provisioning);
    }

    public function testTheFounderOwnsTheTenantOnceHoweverOftenTheStepRuns(): void
    {
        $this->createOwner();
        $this->createOwner();

        $memberships = $this->memberships->all();
        self::assertCount(1, $memberships);
        self::assertTrue($this->founder->equals($memberships[0]->userId()));
        self::assertSame(MembershipRole::Owner, $memberships[0]->role());
        self::assertSame([['grant', sprintf('tenant:%s#owner@user:%s', $this->tenant->tenantId(), $this->founder->toRfc4122())]], $this->audit->recorded());
        self::assertSame([], $this->events->recorded(), 'No event names a tenant that is not active.');
    }

    public function testTheTenantHasEachDefaultRoleOnceHoweverOftenTheStepRuns(): void
    {
        $this->createRoles();
        $this->createRoles();

        self::assertSame([DefaultRole::Administrator, DefaultRole::Auditor], array_map(static fn(Role $role): ?DefaultRole => $role->defaultRole(), $this->roles->all()));
        self::assertSame($this->grantsOfTheRoles('grant', ...$this->roles->all()), $this->audit->recorded());
        self::assertSame([], $this->events->recorded(), 'No event names a tenant that is not active.');
    }

    public function testADefaultRoleThatAnEarlierAttemptLeftOutIsCreated(): void
    {
        $this->roles->add(Role::default($this->tenant, Role::newId(), DefaultRole::Auditor, new DateTimeImmutable(self::NOW)));

        $this->createRoles();

        self::assertSame([DefaultRole::Auditor, DefaultRole::Administrator], array_map(static fn(Role $role): ?DefaultRole => $role->defaultRole(), $this->roles->all()));
    }

    public function testTheAccessOfTheTenantIsWritten(): void
    {
        new GrantTenantAccessCommandHandler($this->provisioned(), $this->access)(new GrantTenantAccessCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));

        self::assertSame(['tenant:' . $this->tenant->tenantId()], $this->access->granted());
    }

    public function testTheActivationReportsTheTenantItsOwnerAndItsRolesOnce(): void
    {
        $this->createOwner();
        $this->createRoles();

        $this->activate();
        $this->activate();

        self::assertSame(TenantStatus::Active, $this->tenant->status());
        self::assertSame([
            ['tenant.created', (string) $this->tenant->tenantId()],
            ['membership.created', (string) ($this->memberships->all()[0] ?? self::fail('No membership.'))->id()],
            ...array_map(static fn(Role $role): array => ['role.created', (string) $role->id()], $this->roles->all()),
        ], $this->events->recorded());
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testATenantWithoutItsOwnerOrItsRolesIsNotActivated(bool $owner, bool $roles): void
    {
        if ($owner) {
            $this->createOwner();
        }
        if ($roles) {
            $this->createRoles();
        }

        try {
            $this->activate();
            self::fail('The tenant was activated.');
        } catch (LogicException) {
            self::assertSame(TenantStatus::Provisioning, $this->tenant->status());
            self::assertSame([], $this->events->recorded());
        }
    }

    public function testTheCompensationLeavesAFailedTenantWithoutOwnerRolesAndAccessAndReportsNothing(): void
    {
        $this->createOwner();
        $this->createRoles();
        $roles = $this->roles->all();
        $granted = $this->audit->recorded();

        for ($run = 0; $run < 2; ++$run) {
            $this->removeRoles();
            $this->revokeAccess();
            $this->failProvisioning();
        }

        self::assertSame(TenantStatus::Failed, $this->tenant->status());
        self::assertSame([[], []], [$this->memberships->all(), $this->roles->all()]);
        self::assertSame(
            [...$granted, ...$this->grantsOfTheRoles('revoke', ...$roles), ['revoke', sprintf('tenant:%s#owner@user:%s', $this->tenant->tenantId(), $this->founder->toRfc4122())]],
            $this->audit->recorded(),
        );
        self::assertSame([['remove', 'service:identity', self::PERMISSIONS], ['remove', 'service:identity', ['can_view_audit_log']]], $this->roleAccess->recorded());
        self::assertSame(array_fill(0, 2, 'tenant:' . $this->tenant->tenantId()), $this->access->revoked());
        self::assertSame([], $this->events->recorded());
    }

    public function testTheLastStepOfTheCompensationRemovesWhatALateAttemptWrote(): void
    {
        $this->createOwner();
        $this->removeRoles();
        $this->revokeAccess();
        $this->createRoles();

        $this->failProvisioning();

        self::assertSame([[], []], [$this->memberships->all(), $this->roles->all()]);
        self::assertSame(array_fill(0, 2, 'tenant:' . $this->tenant->tenantId()), $this->access->revoked());
    }

    #[TestWith([TenantStatus::Active])]
    #[TestWith([TenantStatus::Suspended])]
    #[TestWith([TenantStatus::Deleting])]
    public function testTheCompensationTakesNothingFromATenantThatIsNotProvisioning(TenantStatus $status): void
    {
        $this->tenant = $this->tenant($status);
        $this->memberships->add(Membership::owner($this->tenant, Membership::newId(), $this->founder, new DateTimeImmutable(self::NOW)));
        $this->roles->add(Role::default($this->tenant, Role::newId(), DefaultRole::Auditor, new DateTimeImmutable(self::NOW)));

        $this->removeRoles();
        $this->revokeAccess();
        $this->failProvisioning();

        self::assertSame($status, $this->tenant->status());
        self::assertSame([1, 1], [count($this->memberships->all()), count($this->roles->all())]);
        self::assertSame([[], [], []], [$this->access->revoked(), $this->roleAccess->recorded(), $this->audit->recorded()]);
    }

    #[TestWith([TenantStatus::Suspended])]
    #[TestWith([TenantStatus::Deleting])]
    #[TestWith([TenantStatus::Failed])]
    public function testATenantInAnotherStatusIsNotActivated(TenantStatus $status): void
    {
        $this->tenant = $this->tenant($status);
        $this->memberships->add(Membership::owner($this->tenant, Membership::newId(), $this->founder, new DateTimeImmutable(self::NOW)));
        foreach (DefaultRole::cases() as $role) {
            $this->roles->add(Role::default($this->tenant, Role::newId(), $role, new DateTimeImmutable(self::NOW)));
        }

        try {
            $this->activate();
            self::fail('The tenant was activated.');
        } catch (TenantNotProvisioning) {
            self::assertSame($status, $this->tenant->status());
            self::assertSame([], $this->events->recorded());
        }
    }

    public function testNoStepOfAnotherRunChangesTheTenant(): void
    {
        $this->createOwner();
        $this->createRoles();
        $recorded = $this->audit->recorded();
        $this->run = new Ulid();

        foreach ([$this->createOwner(...), $this->createRoles(...), $this->activate(...)] as $step) {
            try {
                $step();
                self::fail('The step ran.');
            } catch (TenantNotProvisioning) {
                self::assertSame(TenantStatus::Provisioning, $this->tenant->status());
            }
        }
        $this->removeRoles();
        $this->revokeAccess();
        $this->failProvisioning();

        self::assertSame(TenantStatus::Provisioning, $this->tenant->status());
        self::assertSame([1, 2, $recorded, [], []], [count($this->memberships->all()), count($this->roles->all()), $this->audit->recorded(), $this->access->revoked(), $this->events->recorded()]);
    }

    #[TestWith([TenantStatus::Failed])]
    #[TestWith([TenantStatus::Active])]
    #[TestWith([TenantStatus::Deleting])]
    public function testAStepRefusesATenantThatIsNotProvisioning(TenantStatus $status): void
    {
        $this->tenant = $this->tenant($status);

        foreach ([$this->createOwner(...), $this->createRoles(...)] as $step) {
            try {
                $step();
                self::fail('The step ran.');
            } catch (TenantNotProvisioning) {
                self::assertSame([[], []], [$this->memberships->all(), $this->roles->all()]);
            }
        }
    }

    public function testAnOperatorStartsAFailedProvisioningAgain(): void
    {
        $this->tenant = $this->tenant(TenantStatus::Failed);

        $this->restart($this->tenant->tenantId());

        self::assertSame(TenantStatus::Provisioning, $this->tenant->status());
        self::assertSame([['restart', (string) $this->tenant->tenantId()]], $this->provisioning->recorded());
    }

    public function testOnlyAFailedProvisioningStartsAgain(): void
    {
        try {
            $this->restart($this->tenant->tenantId());
            self::fail('A running provisioning started again.');
        } catch (TenantStatusTransitionNotAllowed) {
            self::assertSame([], $this->provisioning->recorded());
        }

        $this->expectException(TenantNotFound::class);

        $this->restart(new Ulid());
    }

    private function tenant(TenantStatus $status): Tenant
    {
        $now = new DateTimeImmutable(self::NOW);
        $tenant = Tenants::in($status, Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $this->founder, $now);
        $this->tenants->add($tenant);

        return $tenant;
    }

    private function createOwner(): void
    {
        new CreateTenantOwnerCommandHandler($this->provisioned(), $this->memberships, $this->audit, new MockClock(self::NOW))(new CreateTenantOwnerCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function createRoles(): void
    {
        new CreateDefaultRolesCommandHandler($this->provisioned(), $this->defaultRoles(), new MockClock(self::NOW))(new CreateDefaultRolesCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function activate(): void
    {
        new ActivateTenantCommandHandler($this->tenants, $this->memberships, $this->roles, $this->events, new MockClock(self::NOW))(new ActivateTenantCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function removeRoles(): void
    {
        new RemoveDefaultRolesCommandHandler($this->provisioned(), $this->defaultRoles())(new RemoveDefaultRolesCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function revokeAccess(): void
    {
        new RevokeTenantAccessCommandHandler($this->provisioned(), $this->access)(new RevokeTenantAccessCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function failProvisioning(): void
    {
        new FailTenantProvisioningCommandHandler($this->provisioned(), $this->memberships, $this->defaultRoles(), $this->access, $this->audit, new MockClock(self::NOW), new NullLogger())(new FailTenantProvisioningCommand(self::service(), $this->tenant->tenantId(), $this->run ?? $this->tenant->provisioningRun()));
    }

    private function restart(Ulid $tenantId): void
    {
        new RestartTenantProvisioningCommandHandler($this->tenants, $this->provisioning, new MockClock(self::NOW))(new RestartTenantProvisioningCommand(self::service(), $tenantId));
    }

    private function provisioned(): ProvisionedTenant
    {
        return new ProvisionedTenant($this->tenants);
    }

    private function defaultRoles(): DefaultRoles
    {
        return new DefaultRoles($this->roles, $this->roleAccess, $this->audit);
    }

    private static function service(): Principal
    {
        return Principal::service('identity');
    }

    /**
     * @return list<array{string, string}> each permission of the roles as its tuple
     */
    private function grantsOfTheRoles(string $change, Role ...$roles): array
    {
        $grants = [];
        foreach ($roles as $role) {
            foreach (DefaultRole::Auditor === $role->defaultRole() ? ['can_view_audit_log'] : self::PERMISSIONS as $permission) {
                $grants[] = [$change, sprintf('tenant:%1$s#%2$s@role:%1$s/%3$s#assignee', $this->tenant->tenantId(), $permission, $role->id())];
            }
        }

        return $grants;
    }
}

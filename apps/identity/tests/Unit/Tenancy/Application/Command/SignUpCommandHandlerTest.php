<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommand;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommandHandler;
use GardenManager\Identity\Tenancy\Application\DefaultRoles;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;
use GardenManager\Identity\Tenancy\Domain\Policy\SignUpPolicy;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationAdminRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryRoleRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(SignUpCommandHandler::class)]
#[CoversClass(PersonalPrincipal::class)]
final class SignUpCommandHandlerTest extends TestCase
{
    private const string NOW = '2026-12-13 09:00:00+00:00';

    private InMemoryOrganizationRepository $organizations;
    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private InMemoryRoleRepository $roles;
    private InMemoryOrganizationAdminRepository $organizationAdmins;
    private Uuid $principalId;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->memberships = new InMemoryMembershipRepository();
        $this->tenants = new InMemoryTenantRepository($this->memberships);
        $this->users = new InMemoryUserRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $this->roles = new InMemoryRoleRepository();
        $this->organizationAdmins = new InMemoryOrganizationAdminRepository();
        $this->principalId = Uuid::v4();
        $this->users->provision($this->principalId, 'Alice Example', 'alice@example.com');
    }

    public function testCreatesThePersonalOrganizationAndItsActiveTenant(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        $organization = $this->organizations->findPersonal($this->principalId);
        self::assertNotNull($organization);
        self::assertTrue($command->organizationId->equals($organization->id()));
        self::assertSame('Alice Example', $organization->name());
        self::assertEquals(new DateTimeImmutable(self::NOW), $organization->createdAt());
        $tenants = $this->tenants->all();
        self::assertCount(1, $tenants);
        self::assertTrue($command->tenantId->equals($tenants[0]->tenantId()));
        self::assertTrue($organization->id()->equals($tenants[0]->organizationId()));
        self::assertSame(['Alice Example', TenantStatus::Active], [$tenants[0]->name(), $tenants[0]->status()]);
    }

    public function testThePrincipalOwnsTheTenant(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        $memberships = $this->memberships->all();
        self::assertCount(1, $memberships);
        self::assertTrue($command->tenantId->equals($memberships[0]->tenantId()));
        self::assertTrue($this->principalId->equals($memberships[0]->userId()));
        self::assertEquals(new DateTimeImmutable(self::NOW), $memberships[0]->createdAt());
    }

    public function testReportsTheOrganizationTheTenantTheOwnerMembershipAndTheDefaultRoles(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        self::assertSame([
            ['organization.created', (string) $command->organizationId],
            ['tenant.created', (string) $command->tenantId],
            ['membership.created', (string) ($this->memberships->all()[0] ?? self::fail('No membership.'))->id()],
            ...array_map(static fn(Role $role): array => ['role.created', (string) $role->id()], $this->roles->all()),
        ], $this->events->recorded());
        self::assertSame([DefaultRole::Administrator, DefaultRole::Auditor], array_map(static fn(Role $role): ?DefaultRole => $role->defaultRole(), $this->roles->all()));
    }

    public function testThePrincipalAdministersTheOrganizationAndOwnsTheTenantOnceTheTransactionCommits(): void
    {
        $command = $this->command(emailVerified: true);

        $this->handler(true)($command);

        $admins = $this->organizationAdmins->ofOrganizationForShare($command->organizationId);
        self::assertCount(1, $admins);
        self::assertTrue($this->principalId->equals($admins[0]->userId()));
        $user = 'user:' . $this->principalId->toRfc4122();
        self::assertSame([
            sprintf('organization:%s#admin@%s', $command->organizationId, $user),
            sprintf('tenant:%s#organization@organization:%s', $command->tenantId, $command->organizationId),
            sprintf('tenant:%s#owner@%s', $command->tenantId, $user),
            ...array_merge(...array_map(static fn(Role $role): array => array_map(static fn(TupleKey $tuple): string => $tuple->toString(), TenancyTuples::ofRole($role)), $this->roles->all())),
        ], $this->access->granted());
        $recorded = array_column($this->audit->recorded(), 1);
        self::assertSame(sprintf('tenant:%s#owner@%s', $command->tenantId, $user), $recorded[0] ?? null);
        self::assertCount(6, $recorded, 'The owner of the tenant and the five permissions of the default roles are recorded; the admin of the organization is a permission of the cell.');
        self::assertSame([], array_filter($recorded, static fn(string $tuple): bool => str_starts_with($tuple, 'organization:')));
    }

    public function testAPrincipalWithoutAUserRecordSignsUpToNothing(): void
    {
        $this->users = new InMemoryUserRepository();

        try {
            $this->handler(true)($this->command(emailVerified: true));
            self::fail('A principal without a user record signed up.');
        } catch (UserNotFound) {
            self::assertSame([[], [], [], [], [], []], [$this->organizations->all(), $this->tenants->all(), $this->memberships->all(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
        }
    }

    public function testAPrincipalWithAPersonalOrganizationGetsNoOther(): void
    {
        $this->handler(true)($this->command(emailVerified: true));

        $this->handler(false)($this->command(emailVerified: false));

        self::assertCount(1, $this->organizations->all());
        self::assertCount(1, $this->tenants->all());
        self::assertCount(1, $this->memberships->all());
        self::assertCount(2, $this->roles->all());
        self::assertCount(5, $this->events->recorded());
        self::assertCount(10, $this->access->granted());
    }

    public function testAConcurrentSignUpThatStoredItsOrganizationFirstWins(): void
    {
        $winner = Organization::personal(Organization::newId(), $this->principalId, 'Alice Example', new DateTimeImmutable(self::NOW));
        $this->organizations->racedBy = $winner;

        $this->handler(true)($this->command(emailVerified: true));

        self::assertSame([$winner], $this->organizations->all());
        self::assertSame([[], [], [], [], []], [$this->tenants->all(), $this->memberships->all(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
    }

    public function testAnEmailThatIsNotVerifiedCreatesNothing(): void
    {
        try {
            $this->handler(true)($this->command(emailVerified: false));
            self::fail('The sign-up was not refused.');
        } catch (EmailNotVerified) {
            self::assertSame([[], [], [], [], [], []], [$this->organizations->all(), $this->tenants->all(), $this->memberships->all(), $this->events->recorded(), $this->access->granted(), $this->audit->recorded()]);
        }
    }

    public function testAnInviteOnlyCellCreatesNothing(): void
    {
        $this->expectException(SelfSignUpDisabled::class);

        $this->handler(false)($this->command(emailVerified: true));
    }

    public function testAServiceHasNoPersonalOrganization(): void
    {
        $this->expectException(LogicException::class);

        $this->handler(true)(new SignUpCommand(Principal::service('audit'), Organization::newId(), Tenant::newId(), 'Audit', true));
    }

    private function handler(bool $selfSignUp): SignUpCommandHandler
    {
        return new SignUpCommandHandler($this->organizations, $this->organizationAdmins, $this->tenants, $this->memberships, UserQueries::of($this->users), new SignUpPolicy($selfSignUp), new MockClock(self::NOW), $this->events, $this->access, $this->audit, new DefaultRoles($this->roles, $this->events, $this->audit));
    }

    private function command(bool $emailVerified): SignUpCommand
    {
        return new SignUpCommand(Principal::user($this->principalId), Organization::newId(), Tenant::newId(), ' Alice Example ', $emailVerified);
    }
}

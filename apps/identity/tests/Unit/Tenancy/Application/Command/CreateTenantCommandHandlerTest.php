<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\NotAUser;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(CreateTenantCommandHandler::class)]
final class CreateTenantCommandHandlerTest extends TestCase
{
    private const string NOW = '2026-12-13 09:00:00+00:00';

    private InMemoryOrganizationRepository $organizations;
    private InMemoryTenantRepository $tenants;
    private InMemoryMembershipRepository $memberships;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private Organization $organization;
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
        $this->organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::NOW));
        $this->organizations->add($this->organization);
        $this->principalId = Uuid::v4();
        $this->users->provision($this->principalId, 'Jo Example', 'jo@example.com');
    }

    public function testCreatesAnActiveTenantOfTheOrganization(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, ' North plots '));

        $tenant = $this->tenants->find($tenantId);
        self::assertNotNull($tenant);
        self::assertSame(['North plots', TenantStatus::Active], [$tenant->name(), $tenant->status()]);
        self::assertTrue($this->organization->id()->equals($tenant->organizationId()));
    }

    public function testTheTenantOfItsOrganizationAndItsOwnerAreGrantedAfterTheCommit(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, 'North plots'));

        self::assertSame([
            sprintf('tenant:%s#organization@organization:%s', $tenantId, $this->organization->id()),
            sprintf('tenant:%s#owner@user:%s', $tenantId, $this->principalId->toRfc4122()),
        ], $this->access->granted());
        self::assertSame([], $this->access->revoked());
    }

    public function testTheGrantOfTheOwnerIsRecordedInTheAuditLogOfTheTenant(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, 'North plots'));

        self::assertSame([['grant', sprintf('tenant:%s#owner@user:%s', $tenantId, $this->principalId->toRfc4122())]], $this->audit->recorded());
    }

    public function testTheCreatorIsTheOnlyMemberAndOwnsTheTenant(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, 'North plots'));

        $memberships = $this->memberships->all();
        self::assertCount(1, $memberships);
        self::assertTrue($tenantId->equals($memberships[0]->tenantId()));
        self::assertTrue($this->principalId->equals($memberships[0]->userId()));
        self::assertEquals(new DateTimeImmutable(self::NOW), $memberships[0]->createdAt());
    }

    public function testReportsTheTenantAndThenItsOwnerMembership(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, 'North plots'));

        self::assertSame([['tenant.created', (string) $tenantId], ['membership.created', (string) ($this->memberships->all()[0] ?? self::fail('No membership.'))->id()]], $this->events->recorded());
    }

    public function testAnUnknownOrganizationGetsNoTenant(): void
    {
        $this->assertCreatesNothing(
            new CreateTenantCommand(Principal::user($this->principalId), Organization::newId(), Tenant::newId(), 'North plots'),
            OrganizationNotFound::class,
        );
    }

    public function testAPrincipalWithoutAUserRecordGetsNoTenant(): void
    {
        $this->assertCreatesNothing(
            new CreateTenantCommand(Principal::user(Uuid::v4()), $this->organization->id(), Tenant::newId(), 'North plots'),
            UserNotFound::class,
        );
    }

    public function testAServiceCannotOwnATenant(): void
    {
        $this->assertCreatesNothing(
            new CreateTenantCommand(Principal::service('audit'), $this->organization->id(), Tenant::newId(), 'North plots'),
            NotAUser::class,
        );
    }

    public function testThePrincipalNeedsToBeAllowedToCreateATenantOfTheOrganization(): void
    {
        $attributes = new ReflectionClass(CreateTenantCommand::class)->getAttributes(RequiresPermission::class);

        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();
        self::assertSame(['can_create_tenant', 'organizationId'], [$permission->permission, $permission->objectProperty()]);
    }

    /**
     * @param class-string<Throwable> $refusal
     */
    private function assertCreatesNothing(CreateTenantCommand $command, string $refusal): void
    {
        try {
            $this->handler()($command);
            self::fail('The tenant was created.');
        } catch (Throwable $exception) {
            self::assertInstanceOf($refusal, $exception);
            self::assertSame([[], [], [], []], [$this->tenants->all(), $this->memberships->all(), $this->events->recorded(), $this->audit->recorded()]);
        }
    }

    private function handler(): CreateTenantCommandHandler
    {
        return new CreateTenantCommandHandler($this->organizations, $this->tenants, $this->memberships, UserQueries::of($this->users), new MockClock(self::NOW), $this->events, $this->access, $this->audit);
    }
}

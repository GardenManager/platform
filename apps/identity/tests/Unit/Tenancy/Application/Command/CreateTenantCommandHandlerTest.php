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
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenantProvisioning;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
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
    private InMemoryUserRepository $users;
    private RecordedTenantProvisioning $provisioning;
    private Organization $organization;
    private Uuid $principalId;

    protected function setUp(): void
    {
        $this->organizations = new InMemoryOrganizationRepository();
        $this->tenants = new InMemoryTenantRepository();
        $this->users = new InMemoryUserRepository();
        $this->provisioning = new RecordedTenantProvisioning();
        $this->organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::NOW));
        $this->organizations->add($this->organization);
        $this->principalId = Uuid::v4();
        $this->users->provision($this->principalId, 'Jo Example', 'jo@example.com');
    }

    public function testStoresAProvisioningTenantOfTheOrganizationForItsFounderAndStartsItsProvisioning(): void
    {
        $tenantId = Tenant::newId();

        $this->handler()(new CreateTenantCommand(Principal::user($this->principalId), $this->organization->id(), $tenantId, ' North plots '));

        $tenant = $this->tenants->find($tenantId);
        self::assertNotNull($tenant);
        self::assertSame(['North plots', TenantStatus::Provisioning], [$tenant->name(), $tenant->status()]);
        self::assertTrue($this->organization->id()->equals($tenant->organizationId()));
        self::assertTrue($this->principalId->equals($tenant->founderId()));
        self::assertSame([['start', (string) $tenantId]], $this->provisioning->recorded());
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
            self::assertSame([[], []], [$this->tenants->all(), $this->provisioning->recorded()]);
        }
    }

    private function handler(): CreateTenantCommandHandler
    {
        return new CreateTenantCommandHandler($this->organizations, $this->tenants, UserQueries::of($this->users), new MockClock(self::NOW), $this->provisioning);
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationNotFound;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CreateTenantCommandHandler::class)]
final class CreateTenantCommandHandlerTest extends TestCase
{
    public function testCreatesAnActiveTenantOfTheOrganization(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $tenants = new InMemoryTenantRepository();
        $organization = Organization::create(Organization::newId(), 'Riverside Allotments', new MockClock()->now());
        $organizations->add($organization);
        $tenantId = Tenant::newId();

        new CreateTenantCommandHandler($organizations, $tenants, new MockClock())(
            new CreateTenantCommand(Principal::user(Uuid::v4()), $organization->id(), $tenantId, ' North plots '),
        );

        $tenant = $tenants->find($tenantId);
        self::assertNotNull($tenant);
        self::assertSame(['North plots', TenantStatus::Active], [$tenant->name(), $tenant->status()]);
        self::assertTrue($organization->id()->equals($tenant->organizationId()));
    }

    public function testAnUnknownOrganizationGetsNoTenant(): void
    {
        $tenants = new InMemoryTenantRepository();

        try {
            new CreateTenantCommandHandler(new InMemoryOrganizationRepository(), $tenants, new MockClock())(
                new CreateTenantCommand(Principal::user(Uuid::v4()), Organization::newId(), Tenant::newId(), 'North plots'),
            );
            self::fail('A tenant of an unknown organization was created.');
        } catch (OrganizationNotFound) {
            self::assertSame([], $tenants->all());
        }
    }

    public function testThePrincipalNeedsToBeAllowedToCreateATenantOfTheOrganization(): void
    {
        $attributes = new ReflectionClass(CreateTenantCommand::class)->getAttributes(RequiresPermission::class);

        self::assertCount(1, $attributes);
        $permission = $attributes[0]->newInstance();
        self::assertSame(['can_create_tenant', 'organizationId'], [$permission->permission, $permission->objectProperty()]);
    }
}

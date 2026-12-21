<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Attribute;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequiresPermission::class)]
final class RequiresPermissionTest extends TestCase
{
    public function testChecksTheTenantByDefault(): void
    {
        self::assertSame('tenantId', new RequiresPermission('can_manage_members')->objectProperty());
    }

    public function testGuardsNoAccessChangeByDefault(): void
    {
        self::assertFalse(new RequiresPermission('can_manage_tenant')->accessChange);
        self::assertTrue(new RequiresPermission('can_manage_members', accessChange: true)->accessChange);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'blank permission' => ['', 'tenant'];
        yield 'permission with spaces' => ['Manage members', 'tenant'];
        yield 'object type with capitals' => ['can_manage_members', 'Tenant'];
    }

    #[DataProvider('invalidDeclarations')]
    public function testRefusesAPermissionOrObjectThatIsNotAnIdentifier(string $permission, string $object): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RequiresPermission($permission, $object);
    }

    public function testReadsTheIdOfAnotherObjectFromItsProperty(): void
    {
        self::assertSame('organizationId', new RequiresPermission('can_create_tenant', 'organization')->objectProperty());
    }
}

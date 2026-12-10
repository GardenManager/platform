<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Attribute;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequiresPermission::class)]
final class RequiresPermissionTest extends TestCase
{
    public function testChecksTheTenantByDefault(): void
    {
        self::assertSame('tenantId', new RequiresPermission('can_manage_members')->objectProperty());
    }

    public function testReadsTheIdOfAnotherObjectFromItsProperty(): void
    {
        self::assertSame('organizationId', new RequiresPermission('can_create_tenant', 'organization')->objectProperty());
    }
}

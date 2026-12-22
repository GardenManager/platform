<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Authorization;

use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The catalog of the permissions that a role may hold against the model of contracts/authz: every relation of `tenant`,
 * of every module, that a tuple may give to the assignees of a role, and nothing else.
 */
#[CoversClass(RolePermission::class)]
final class RolePermissionTest extends TestCase
{
    public function testTheCatalogIsEveryRelationOfTheTenantThatTakesTheAssigneesOfARole(): void
    {
        $model = AuthorizationModel::fromFile(dirname(__DIR__, 5) . '/contracts/authz/model.json');

        self::assertEqualsCanonicalizing($model->relationsOf('tenant', 'role#assignee'), RolePermission::values());
    }

    public function testTheCatalogKeepsTheOrderOfThePermissionsOfATenant(): void
    {
        self::assertSame(array_values(array_intersect(TenantPermissionCatalog::PERMISSIONS, RolePermission::values())), RolePermission::values());
    }
}

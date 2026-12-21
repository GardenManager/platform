<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Authorization;

use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Platform\Authz\Testing\AuthorizationModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The catalog of GET /v1/tenants/{tenantId}/me/permissions against the model of contracts/authz: every `can_*`
 * relation of `tenant`, of every module, and nothing else.
 */
#[CoversClass(TenantPermissionCatalog::class)]
final class TenantPermissionCatalogTest extends TestCase
{
    private const string PERMISSION_PREFIX = 'can_';

    public function testTheCatalogIsEveryPermissionOfTheTenantInTheModel(): void
    {
        $model = AuthorizationModel::fromFile(dirname(__DIR__, 5) . '/contracts/authz/model.json');

        self::assertSame([], self::uncatalogued($model), 'Every can_* relation of tenant is in TenantPermissionCatalog::PERMISSIONS.');
        self::assertEqualsCanonicalizing(self::permissionsOf($model), TenantPermissionCatalog::PERMISSIONS, 'The catalog holds the can_* relations of tenant and nothing else.');
        self::assertSame(TenantPermissionCatalog::PERMISSIONS, array_values(array_unique(TenantPermissionCatalog::PERMISSIONS)));
    }

    public function testARelationOfTheTenantMissingFromTheCatalogIsNamed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'model');
        self::assertIsString($file);
        try {
            file_put_contents($file, json_encode(['schema_version' => '1.2', 'type_definitions' => [
                ['type' => 'user'],
                ['type' => 'tenant', 'relations' => array_fill_keys(['member', ...TenantPermissionCatalog::PERMISSIONS, 'can_prune_plots'], ['this' => new \stdClass()])],
            ]], JSON_THROW_ON_ERROR));

            self::assertSame(['can_prune_plots'], self::uncatalogued(AuthorizationModel::fromFile($file)));
        } finally {
            unlink($file);
        }
    }

    /**
     * The permissions of `tenant` in the model that the catalog lacks.
     *
     * @return list<string>
     */
    private static function uncatalogued(AuthorizationModel $model): array
    {
        return array_values(array_diff(self::permissionsOf($model), TenantPermissionCatalog::PERMISSIONS));
    }

    /**
     * The `can_*` relations of `tenant` in the model.
     *
     * @return list<string>
     */
    private static function permissionsOf(AuthorizationModel $model): array
    {
        return array_values(array_filter($model->relations('tenant'), static fn(string $relation): bool => str_starts_with($relation, self::PERMISSION_PREFIX)));
    }
}

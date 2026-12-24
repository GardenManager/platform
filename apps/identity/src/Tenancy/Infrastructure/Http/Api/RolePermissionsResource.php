<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use GardenManager\Identity\Tenancy\Application\View\RolePermissionView;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The catalog of the permissions that a role of a tenant may hold, fixed in the authorization model.
 */
#[TenantLess(reason: 'The catalog is the same in every tenant.')]
#[ApiResource(
    shortName: 'RolePermissions',
    operations: [
        new Get(
            uriTemplate: '/permissions',
            description: 'The permissions that a role of a tenant may hold, in the order of the catalog, each with the translation keys of its label and its description, whose texts are the client\'s.',
            provider: RolePermissionsProvider::class,
            extraProperties: ['audit' => new RouteAudit(AuditClassification::NotAudited, reason: 'The catalog is the same for everybody.')],
            name: 'role_permissions',
        ),
    ],
)]
final readonly class RolePermissionsResource
{
    /**
     * @param list<RolePermissionView> $permissions
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'permission' => ['type' => 'string', 'enum' => RolesResource::PERMISSIONS['items']['enum']],
                    'labelKey' => ['type' => 'string'],
                    'descriptionKey' => ['type' => 'string'],
                ],
                'required' => ['permission', 'labelKey', 'descriptionKey'],
            ],
        ])]
        public array $permissions,
    ) {}
}

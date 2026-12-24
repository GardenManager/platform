<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Application\View\MyPermissionsView;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The permissions of the catalog that the principal holds on the tenant of the URL, which a client shows or hides its
 * actions by; the APIs check every permission again.
 */
#[ApiResource(
    shortName: 'MyPermissions',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/me/permissions',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'The permissions of the tenant that the principal holds, in the order of the catalog.',
            provider: MyPermissionsProvider::class,
            extraProperties: ['audit' => new RouteAudit(AuditClassification::NotAudited, reason: 'The permissions are those of the caller, which web reads for every page.')],
            name: 'my_permissions',
        ),
    ],
)]
final readonly class MyPermissionsResource
{
    /**
     * @param list<non-empty-string> $permissions
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => ['type' => 'string', 'enum' => TenantPermissionCatalog::PERMISSIONS],
            'uniqueItems' => true,
        ])]
        public array $permissions,
    ) {}

    public static function fromView(MyPermissionsView $view): self
    {
        return new self($view->permissions);
    }
}

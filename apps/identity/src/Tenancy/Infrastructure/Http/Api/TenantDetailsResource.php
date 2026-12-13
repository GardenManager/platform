<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Patch;
use GardenManager\Identity\Tenancy\Application\Dto\RenameTenantInput;
use GardenManager\Identity\Tenancy\Application\View\TenantView;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The tenant of the URL, inside its own tenant. The GET that API Platform needs for an item is not exposed: it answers
 * 404 under the tenant prefix, where API Platform would otherwise add a route outside it.
 */
#[ApiResource(
    shortName: 'TenantDetails',
    operations: [
        new Patch(
            uriTemplate: '/tenants/{tenantId}',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Gives the tenant another name.',
            input: RenameTenantInput::class,
            read: false,
            processor: RenameTenantProcessor::class,
            name: 'rename_tenant',
        ),
        new NotExposed(
            uriTemplate: '/tenants/{tenantId}',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
        ),
    ],
)]
final readonly class TenantDetailsResource
{
    public function __construct(
        #[ApiProperty(identifier: false)]
        public string $id,
        public string $organizationId,
        public string $name,
        public string $status,
    ) {}

    public static function fromView(TenantView $view): self
    {
        return new self((string) $view->id, (string) $view->organizationId, $view->name, $view->status);
    }
}

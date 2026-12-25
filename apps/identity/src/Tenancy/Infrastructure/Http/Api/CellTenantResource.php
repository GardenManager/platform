<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use GardenManager\Identity\Tenancy\Application\View\TenantView;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;

/**
 * A tenant as the operator of the cell sees it, in whatever status.
 */
#[TenantLess(reason: 'The operator of the cell is no member of the tenant, and the gate of a tenant that is not active refuses everyone.')]
#[ApiResource(
    shortName: 'CellTenant',
    operations: [
        new Get(
            uriTemplate: '/cell/tenants/{id}',
            uriVariables: ['id'],
            requirements: ['id' => Requirement::ULID],
            description: 'A tenant of the cell with its name and status, for the operator of the cell.',
            provider: CellTenantProvider::class,
            extraProperties: ['problems' => [TenantNotFound::class], 'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'identity.tenant', id: 'id')],
            name: 'cell_tenant',
        ),
    ],
)]
final readonly class CellTenantResource implements ReportsRead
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

    public function readIds(): array
    {
        return [Ulid::fromString($this->id)];
    }
}

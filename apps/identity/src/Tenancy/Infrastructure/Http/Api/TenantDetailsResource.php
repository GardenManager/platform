<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use GardenManager\Identity\Tenancy\Application\Dto\RenameTenantInput;
use GardenManager\Identity\Tenancy\Application\View\TenantView;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Concurrency\Versioned;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant of the URL, inside its own tenant.
 */
#[ApiResource(
    shortName: 'TenantDetails',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'The tenant with its name and status.',
            provider: TenantDetailsProvider::class,
            extraProperties: ['audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.tenant', id: 'tenantId')],
            name: 'tenant',
        ),
        new Patch(
            uriTemplate: '/tenants/{tenantId}',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Gives the tenant another name.',
            input: RenameTenantInput::class,
            read: false,
            processor: RenameTenantProcessor::class,
            extraProperties: ['audit' => AuditClassification::Write],
            name: 'rename_tenant',
        ),
    ],
)]
final readonly class TenantDetailsResource implements ReportsRead, Versioned
{
    public function __construct(
        #[ApiProperty(identifier: false)]
        public string $id,
        public string $organizationId,
        public string $name,
        public string $status,
        #[ApiProperty(readable: false, writable: false)]
        private int $version,
    ) {}

    public static function fromView(TenantView $view): self
    {
        return new self((string) $view->id, (string) $view->organizationId, $view->name, $view->status, $view->version);
    }

    public function version(): int
    {
        return $this->version;
    }

    public function readIds(): array
    {
        return [Ulid::fromString($this->id)];
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Ulid;

final readonly class TenantView
{
    public function __construct(
        public Ulid $id,
        public Ulid $organizationId,
        public string $name,
        public string $status,
        public int $version,
    ) {}

    public static function of(Tenant $tenant): self
    {
        return new self($tenant->tenantId(), $tenant->organizationId(), $tenant->name(), $tenant->status()->value, $tenant->revision());
    }
}

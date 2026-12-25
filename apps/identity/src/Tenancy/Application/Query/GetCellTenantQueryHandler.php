<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\TenantView;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCellTenantQueryHandler
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    public function __invoke(GetCellTenantQuery $query): TenantView
    {
        return TenantView::of($this->tenants->find($query->tenantId) ?? throw TenantNotFound::tenant($query->tenantId));
    }
}

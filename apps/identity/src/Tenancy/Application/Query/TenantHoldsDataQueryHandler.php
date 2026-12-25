<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantData;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class TenantHoldsDataQueryHandler
{
    public function __construct(
        private TenantData $data,
    ) {}

    public function __invoke(TenantHoldsDataQuery $query): bool
    {
        return !$this->data->isEmpty($query->tenantId);
    }
}

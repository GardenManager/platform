<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\View\MyTenantsView;
use GardenManager\Identity\Tenancy\Application\View\MyTenantView;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListMyTenantsQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private TenantRepository $tenants,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListMyTenantsQuery $query): MyTenantsView
    {
        $userId = PersonalPrincipal::idOf($query->principal);

        if (null !== $query->before) {
            $tenants = $this->tenants->accessibleBefore($userId, $query->before, $this->pageSize + 1);
            $page = array_reverse(array_slice($tenants, 0, $this->pageSize));
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasPrevious = count($tenants) > $this->pageSize;
            $hasNext = null !== $last && [] !== $this->tenants->accessibleAfter($userId, $last->tenant->tenantId(), 1);
        } else {
            $tenants = $this->tenants->accessibleAfter($userId, $query->after, $this->pageSize + 1);
            $page = array_slice($tenants, 0, $this->pageSize);
            $last = [] === $page ? null : $page[count($page) - 1];
            $hasNext = count($tenants) > $this->pageSize;
            $hasPrevious = null !== $query->after && [] !== $page && [] !== $this->tenants->accessibleBefore($userId, $page[0]->tenant->tenantId(), 1);
        }

        return new MyTenantsView(
            array_map(MyTenantView::of(...), $page),
            $hasNext ? $last?->tenant->tenantId() : null,
            $hasPrevious ? ($page[0] ?? null)?->tenant->tenantId() : null,
        );
    }
}

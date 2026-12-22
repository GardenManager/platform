<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\View\MyTenantsView;
use GardenManager\Identity\Tenancy\Application\View\MyTenantView;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\AccessibleTenant;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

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
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->tenants->accessibleAfter($userId, $after, $limit),
            fn(Ulid $before, int $limit): array => $this->tenants->accessibleBefore($userId, $before, $limit),
            static fn(AccessibleTenant $tenant): Ulid => $tenant->tenant->tenantId(),
        );

        return new MyTenantsView(array_map(MyTenantView::of(...), $page->items), $page->nextAfter, $page->previousBefore);
    }
}

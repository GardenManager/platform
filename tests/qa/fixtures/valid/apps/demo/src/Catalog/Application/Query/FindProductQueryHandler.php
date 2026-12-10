<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Application\Query;

use Fixture\Demo\Catalog\Application\View\ProductView;
use Fixture\Demo\Catalog\Domain\Persistence\ProductCatalog;

final readonly class FindProductQueryHandler
{
    public function __construct(
        private ProductCatalog $catalog,
    ) {}

    public function __invoke(FindProductQuery $query): ?ProductView
    {
        $product = $this->catalog->find($query->sku);

        return null === $product ? null : new ProductView($product->sku, $product->priceInCents);
    }
}

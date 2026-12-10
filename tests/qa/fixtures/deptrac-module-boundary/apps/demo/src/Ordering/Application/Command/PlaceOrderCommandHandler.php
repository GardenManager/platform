<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Application\Command;

use Fixture\Demo\Catalog\Application\Query\FindProductQuery;
use Fixture\Demo\Catalog\Domain\Entity\Product;

final readonly class PlaceOrderCommandHandler
{
    public function __invoke(FindProductQuery $query, Product $product): void {}
}

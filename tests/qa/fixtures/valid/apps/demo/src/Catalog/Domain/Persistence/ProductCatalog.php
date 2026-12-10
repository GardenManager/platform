<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Domain\Persistence;

use Fixture\Demo\Catalog\Domain\Entity\Product;

interface ProductCatalog
{
    public function find(string $sku): ?Product;
}

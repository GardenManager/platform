<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Infrastructure\Persistence;

use Fixture\Demo\Catalog\Domain\Entity\Product;
use Fixture\Demo\Catalog\Domain\Persistence\ProductCatalog;

final readonly class InMemoryProductCatalog implements ProductCatalog
{
    /** @var array<string, Product> */
    private array $products;

    public function __construct(Product ...$products)
    {
        $bySku = [];
        foreach ($products as $product) {
            $bySku[$product->sku] = $product;
        }
        $this->products = $bySku;
    }

    public function find(string $sku): ?Product
    {
        return $this->products[$sku] ?? null;
    }
}

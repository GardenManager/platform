<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Application\View;

final readonly class ProductView
{
    public function __construct(
        public string $sku,
        public int $priceInCents,
    ) {}
}

<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Application\View;

use Fixture\Demo\Catalog\Application\View\ProductView;

final readonly class OrderLineView
{
    public function __construct(
        public ProductView $product,
        public int $quantity,
    ) {}
}

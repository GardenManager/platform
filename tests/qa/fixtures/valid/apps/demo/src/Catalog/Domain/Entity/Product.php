<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Domain\Entity;

use InvalidArgumentException;

final readonly class Product
{
    public function __construct(
        public string $sku,
        public int $priceInCents,
    ) {
        if ($priceInCents < 0) {
            throw new InvalidArgumentException('The price cannot be negative.');
        }
    }
}

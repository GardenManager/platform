<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Domain\Entity;

final readonly class OrderLine
{
    public function __construct(
        public string $sku,
        public int $quantity,
        public int $unitPriceInCents,
    ) {}

    public function totalInCents(): int
    {
        return $this->quantity * $this->unitPriceInCents;
    }
}

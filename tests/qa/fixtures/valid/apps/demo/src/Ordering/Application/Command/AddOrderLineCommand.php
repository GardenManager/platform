<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Application\Command;

final readonly class AddOrderLineCommand
{
    public function __construct(
        public string $sku,
        public int $quantity,
    ) {}
}

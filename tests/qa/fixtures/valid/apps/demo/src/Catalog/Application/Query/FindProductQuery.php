<?php

declare(strict_types=1);

namespace Fixture\Demo\Catalog\Application\Query;

final readonly class FindProductQuery
{
    public function __construct(
        public string $sku,
    ) {}
}

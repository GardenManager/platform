<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Infrastructure;

use Fixture\Demo\Catalog\Application\Query\FindProductQueryHandler;

final readonly class CatalogClient
{
    public function __construct(
        private FindProductQueryHandler $handler,
    ) {}
}

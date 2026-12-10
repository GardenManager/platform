<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Domain\Entity;

use Fixture\Demo\Catalog\Application\Query\FindProductQuery;

final class Order
{
    public function add(FindProductQuery $query): void {}
}

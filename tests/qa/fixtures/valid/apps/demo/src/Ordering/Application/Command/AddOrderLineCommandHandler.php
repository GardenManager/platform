<?php

declare(strict_types=1);

namespace Fixture\Demo\Ordering\Application\Command;

use Fixture\Demo\Catalog\Application\Query\FindProductQuery;
use Fixture\Demo\Catalog\Application\View\ProductView;
use Fixture\Demo\Ordering\Domain\Entity\OrderLine;

final readonly class AddOrderLineCommandHandler
{
    /**
     * @param \Closure(FindProductQuery): ?ProductView $findProduct
     */
    public function __construct(
        private \Closure $findProduct,
    ) {}

    public function __invoke(AddOrderLineCommand $command): ?OrderLine
    {
        $product = ($this->findProduct)(new FindProductQuery($command->sku));

        return null === $product ? null : new OrderLine($product->sku, $command->quantity, $product->priceInCents);
    }
}

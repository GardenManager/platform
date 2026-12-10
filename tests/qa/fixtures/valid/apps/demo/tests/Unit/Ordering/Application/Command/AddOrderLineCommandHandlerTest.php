<?php

declare(strict_types=1);

namespace Fixture\Demo\Tests\Unit\Ordering\Application\Command;

use Fixture\Demo\Catalog\Application\Query\FindProductQuery;
use Fixture\Demo\Catalog\Application\View\ProductView;
use Fixture\Demo\Ordering\Application\Command\AddOrderLineCommand;
use Fixture\Demo\Ordering\Application\Command\AddOrderLineCommandHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AddOrderLineCommandHandler::class)]
final class AddOrderLineCommandHandlerTest extends TestCase
{
    public function testPricesTheLineFromTheCatalog(): void
    {
        $handler = new AddOrderLineCommandHandler(
            static fn(FindProductQuery $query): ProductView => new ProductView($query->sku, 250),
        );

        self::assertSame(750, $handler(new AddOrderLineCommand('rose', 3))?->totalInCents());
    }
}

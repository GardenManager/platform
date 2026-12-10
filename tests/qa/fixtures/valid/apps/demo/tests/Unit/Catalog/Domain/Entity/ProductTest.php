<?php

declare(strict_types=1);

namespace Fixture\Demo\Tests\Unit\Catalog\Domain\Entity;

use Fixture\Demo\Catalog\Domain\Entity\Product;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Product::class)]
final class ProductTest extends TestCase
{
    public function testRejectsNegativePrice(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Product('rose', -1);
    }
}

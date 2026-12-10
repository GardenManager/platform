<?php

declare(strict_types=1);

namespace Fixture\Demo\Tests\Unit\Garden\Domain\Entity;

use Fixture\Demo\Garden\Domain\Entity\Plant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Plant::class)]
final class PlantTest extends TestCase
{
    public function testKeepsTheName(): void
    {
        self::assertSame('rose', new Plant('rose')->name);
    }
}

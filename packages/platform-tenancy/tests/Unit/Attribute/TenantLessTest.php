<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Attribute;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantLess::class)]
final class TenantLessTest extends TestCase
{
    public function testKeepsItsReason(): void
    {
        self::assertSame('Health checks answer for the service.', new TenantLess('Health checks answer for the service.')->reason);
    }

    #[TestWith([''])]
    #[TestWith([" \t\n"])]
    public function testRefusesABlankReason(string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('TenantLess needs a reason.');

        new TenantLess($reason);
    }
}

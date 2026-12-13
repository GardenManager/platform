<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Attribute;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(CrossTenant::class)]
final class CrossTenantTest extends TestCase
{
    public function testKeepsItsReason(): void
    {
        self::assertSame('The deletion sweep visits every tenant.', new CrossTenant('The deletion sweep visits every tenant.')->reason);
    }

    #[TestWith([''])]
    #[TestWith([" \t\n"])]
    public function testRefusesABlankReason(string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('CrossTenant needs a reason.');

        new CrossTenant($reason);
    }
}

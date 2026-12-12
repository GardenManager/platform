<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\Attribute;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HandlesApiFailures::class)]
final class HandlesApiFailuresTest extends TestCase
{
    public function testKeepsItsReason(): void
    {
        self::assertSame('Maps the violations.', new HandlesApiFailures('Maps the violations.')->reason);
    }

    public function testRefusesABlankReason(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new HandlesApiFailures(' ');
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Testing;

use GardenManager\Platform\Messaging\Testing\EventContract;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventContract::class)]
final class EventContractTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function invalidTypes(): iterable
    {
        yield ['audit.created.v1'];
        yield ['audit.sample.created'];
        yield ['audit.sample.created.v0'];
        yield ['../audit.sample.created.v1'];
        yield ["audit.sample.created.v1\n"];
    }

    #[DataProvider('invalidTypes')]
    public function testRejectsInvalidTypeBeforeReadingFiles(string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EventContract(__DIR__, $type);
    }
}

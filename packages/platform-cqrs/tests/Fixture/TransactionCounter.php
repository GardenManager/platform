<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture;

/**
 * The transactions CountingMiddleware saw being begun, committed and rolled back.
 */
final class TransactionCounter
{
    public int $begun = 0;
    public int $committed = 0;
    public int $rolledBack = 0;
}

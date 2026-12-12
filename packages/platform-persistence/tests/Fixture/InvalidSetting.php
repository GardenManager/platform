<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use GardenManager\Platform\Persistence\TransactionSetting;

/**
 * A setting without a prefix, which PostgreSQL refuses.
 */
final readonly class InvalidSetting implements TransactionSetting
{
    public function name(): string
    {
        return 'probe_without_prefix';
    }

    public function value(): string
    {
        return 'refused';
    }
}

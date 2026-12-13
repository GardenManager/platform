<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;

#[TenantLess(reason: '')]
interface BlankReasonRepository
{
    public function all(): iterable;
}

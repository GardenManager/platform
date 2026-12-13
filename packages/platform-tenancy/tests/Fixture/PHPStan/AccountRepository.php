<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'User records belong to no tenant.')]
interface AccountRepository
{
    public function get(Uuid $principalId): object;
}

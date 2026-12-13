<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use GardenManager\Platform\Tenancy\Attribute\CrossTenant;

interface SweepRepository
{
    public const string REASON = 'The deletion sweep visits every tenant.';

    #[CrossTenant(reason: self::REASON)]
    public function due(): iterable;

    #[CrossTenant(' ')]
    public function blank(): iterable;
}

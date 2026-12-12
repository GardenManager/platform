<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;

#[TenantLess(reason: 'The probe of a tenant-less API resource.')]
final readonly class TenantLessResource {}

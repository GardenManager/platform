<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use RuntimeException;

/**
 * Once armed, fails the flush that inserts a tenant: ORM 3.8 calls postPersist once every INSERT of the flush ran, the
 * membership's included, so both rows are written when the request fails.
 */
final class FailAfterTenantInsert
{
    public static bool $armed = false;

    public function postPersist(Tenant $tenant): void
    {
        if (self::$armed) {
            throw new RuntimeException(sprintf('The test failed the flush after tenant %s was inserted.', $tenant->tenantId()));
        }
    }
}

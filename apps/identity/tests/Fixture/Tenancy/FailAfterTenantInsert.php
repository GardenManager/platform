<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use RuntimeException;

/**
 * Once armed, fails the flush right after the INSERT of a tenant, before the INSERT of its membership.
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

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use LogicException;

/**
 * Code read the tenant where there is none: on a tenant-less route, or where no tenant was resolved at all.
 */
final class TenantNotAvailable extends LogicException
{
    public static function tenantLess(string $subject, string $reason): self
    {
        return new self(sprintf('%s is tenant-less, so there is no tenant to read (%s).', $subject, $reason));
    }

    public static function unresolved(): self
    {
        return new self('No tenant was resolved for the current request or message.');
    }
}

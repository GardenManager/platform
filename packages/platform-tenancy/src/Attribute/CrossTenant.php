<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Declares a method of a repository of tenant data cross-tenant: it spans tenants, so it takes no tenant as its
 * first parameter. Row-level security still applies to it on the tenant connection.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class CrossTenant
{
    public function __construct(
        public string $reason,
    ) {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('CrossTenant needs a reason.');
        }
    }
}

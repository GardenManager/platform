<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Declares the routes of a controller class or method, or of an API Platform resource class, tenant-less: they act
 * in no tenant, and reading the TenantContext on them throws. On a repository, it declares that its data belongs to
 * no tenant, so its methods take no tenant.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class TenantLess
{
    public function __construct(
        public string $reason,
    ) {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('TenantLess needs a reason.');
        }
    }
}

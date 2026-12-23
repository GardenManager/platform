<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

/**
 * What the settings of a tenant change, with the ETag that a change names.
 */
final readonly class TenantDetails
{
    public function __construct(
        public string $name,
        public string $etag,
    ) {}
}

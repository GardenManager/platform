<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * What the settings of a tenant change, with the ETag that a change names, and its organization.
 */
final readonly class TenantDetails
{
    public function __construct(
        public string $name,
        public string $etag,
        public Ulid $organizationId,
    ) {}
}

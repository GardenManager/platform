<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

/**
 * What the checker knows of a principal across requests: the tenant of its last check, and until when its own
 * authorization write may still be hidden by the caches of OpenFGA, in Unix time.
 */
final readonly class PrincipalActivityState
{
    public function __construct(
        public ?string $tenant = null,
        public ?float $writtenUntil = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

/**
 * The denials of a principal in the current minute, the one just counted included.
 */
final readonly class DenialCount
{
    public function __construct(
        public int $inTenant,
        public int $inEveryTenant,
    ) {}

    public function isWithinTheLimits(): bool
    {
        return $this->inTenant <= DenialLimit::TENANT_LIMIT && $this->inEveryTenant <= DenialLimit::PRINCIPAL_LIMIT;
    }
}

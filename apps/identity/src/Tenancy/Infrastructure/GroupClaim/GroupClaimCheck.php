<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\GroupClaim;

use GardenManager\Platform\Api\Health\ReadinessCheck;

/**
 * Keeps a pod with an invalid mapping of the group claim from becoming ready, so that a rollout stops at it.
 */
final readonly class GroupClaimCheck implements ReadinessCheck
{
    public function __construct(
        private GroupClaimMappings $mappings,
    ) {}

    public function name(): string
    {
        return 'group_claim';
    }

    public function check(): void
    {
        if ($this->mappings->enabled) {
            $this->mappings->validate();
        }
    }
}

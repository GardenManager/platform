<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use GardenManager\Platform\Observability\Log\PrincipalIdSource;

/**
 * The principal a test names.
 */
final class FixedPrincipalId implements PrincipalIdSource
{
    public ?string $principalId = null;

    public function principalId(): ?string
    {
        return $this->principalId;
    }
}

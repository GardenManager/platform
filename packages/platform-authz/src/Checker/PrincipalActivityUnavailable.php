<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use RuntimeException;
use Throwable;

final class PrincipalActivityUnavailable extends RuntimeException
{
    public static function because(Throwable $cause): self
    {
        return new self(sprintf('The activity of the principals cannot be reached: %s', $cause->getMessage()), 0, $cause);
    }
}

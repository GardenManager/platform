<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * The run of a workflow works on the tenant no more: it ended, or another one took its place.
 */
final class TenantNotInRun extends RuntimeException
{
    public static function of(Ulid $tenantId, Ulid $run): self
    {
        return new self(sprintf('The run %s works on tenant %s no more.', $run, $tenantId));
    }
}

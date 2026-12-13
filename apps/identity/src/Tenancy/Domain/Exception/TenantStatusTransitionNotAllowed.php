<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantStatusTransitionNotAllowed extends ProblemException
{
    public static function of(Ulid $tenantId, TenantStatus $from, TenantStatus $to): self
    {
        return new self(
            sprintf('Tenant %s cannot go from %s to %s.', $tenantId->toString(), $from->value, $to->value),
            ['tenant_id' => $tenantId->toString(), 'from' => $from->value, 'to' => $to->value],
        );
    }

    public function type(): string
    {
        return 'tenant-status-transition-not-allowed';
    }

    public function title(): string
    {
        return 'Tenant status transition not allowed';
    }

    public function status(): int
    {
        return 409;
    }
}

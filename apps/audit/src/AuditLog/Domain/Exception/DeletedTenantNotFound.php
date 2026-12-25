<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

/**
 * No such tenant was deleted, or its audit log is past its retention.
 */
final class DeletedTenantNotFound extends ProblemException
{
    public static function withId(Ulid $tenantId): self
    {
        return new self(sprintf('No tenant %s was deleted.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'deleted-tenant-not-found';
    }

    public function title(): string
    {
        return 'Deleted tenant not found';
    }

    public function status(): int
    {
        return 404;
    }
}

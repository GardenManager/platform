<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class AuditEntryAlreadyRecorded extends ProblemException
{
    public static function ofSourceEvent(?Ulid $tenantId, Ulid $sourceEventId): self
    {
        return new self(
            sprintf('The audit log of %s holds the entry of the audit event %s already.', null === $tenantId ? 'the cell' : 'tenant ' . $tenantId, $sourceEventId),
            ['tenant_id' => $tenantId?->toBase32(), 'source_event_id' => $sourceEventId->toBase32()],
        );
    }

    public function type(): string
    {
        return 'audit-entry-already-recorded';
    }

    public function title(): string
    {
        return 'Audit entry already recorded';
    }

    public function status(): int
    {
        return 409;
    }
}

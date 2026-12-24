<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * The two kinds of entries: what was read, and every other one.
 */
enum AuditKind: string
{
    case Change = 'change';
    case Read = 'read';

    /**
     * @return list<AuditAction>
     */
    public function actions(): array
    {
        return array_values(array_filter(AuditAction::cases(), fn(AuditAction $action): bool => $action->kind() === $this));
    }
}

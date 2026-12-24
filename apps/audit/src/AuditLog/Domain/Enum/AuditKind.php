<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * The kinds of entries, one of each action: what was read, how a user signed in or out or entered the tenant, and every other one.
 */
enum AuditKind: string
{
    case Change = 'change';
    case Read = 'read';
    case Authentication = 'authentication';

    /**
     * @return list<AuditAction>
     */
    public function actions(): array
    {
        return array_values(array_filter(AuditAction::cases(), fn(AuditAction $action): bool => $action->kind() === $this));
    }
}

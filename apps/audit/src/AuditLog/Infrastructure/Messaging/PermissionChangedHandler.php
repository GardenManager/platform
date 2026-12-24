<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Records each grant and revocation of the audit topic in the audit log of its tenant or of the cell, as the audit service: the
 * object of the relation is the resource, and the subject with its relation is the value after a grant and before a
 * revocation.
 */
#[AsEventHandler(self::TYPE)]
#[AsEventHandler(self::CELL_TYPE)]
final readonly class PermissionChangedHandler implements EventHandler
{
    public const string TYPE = 'audit.permission.changed.v1';
    public const string CELL_TYPE = 'audit.cell-permission.changed.v1';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $data = $event->data;
        $object = AuditEventEntries::objectOf($event, $data, 'object');
        $relation = [
            'subject' => AuditEventEntries::text($event, $data, 'subject'),
            'relation' => AuditEventEntries::text($event, $data, 'relation'),
        ];

        match (AuditEventEntries::text($event, $data, 'change')) {
            'grant' => $this->entries->record($event, AuditAction::Grant, $object->resourceType, $object->resourceId, [], $relation),
            'revoke' => $this->entries->record($event, AuditAction::Revoke, $object->resourceType, $object->resourceId, $relation, []),
            default => throw AuditEventEntries::unprocessable($event, 'its change is neither a grant nor a revocation'),
        };
    }
}

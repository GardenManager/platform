<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Records each denied request of the audit topic in the audit log of its tenant or of the cell, as the audit service: the object of
 * the check is the resource, and the permission, what denied it, the route and the class of the message are the
 * values after.
 */
#[AsEventHandler(self::TYPE)]
#[AsEventHandler(self::CELL_TYPE)]
final readonly class AccessDeniedHandler implements EventHandler
{
    public const string TYPE = 'audit.access.denied.v1';
    public const string CELL_TYPE = 'audit.cell-access.denied.v1';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $data = $event->data;
        $object = AuditEventEntries::objectOf($event, $data, 'object');
        $denial = [
            'permission' => AuditEventEntries::text($event, $data, 'permission'),
            'deniedBy' => AuditEventEntries::text($event, $data, 'deniedBy'),
            'route' => AuditEventEntries::text($event, $data, 'route'),
        ];
        if (isset($data->messageClass)) {
            $denial['messageClass'] = AuditEventEntries::text($event, $data, 'messageClass');
        }

        $this->entries->record($event, AuditAction::AccessDenied, $object->resourceType, $object->resourceId, [], $denial);
    }
}

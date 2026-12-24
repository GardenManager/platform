<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use stdClass;
use Symfony\Component\Uid\Uuid;

/**
 * Records each read of the audit topic in the audit log of its tenant or of the cell, as the audit service: the one resource that was
 * read, or none for a list, and the route, the filter, the number and the ids of the resources as the values after.
 */
#[AsEventHandler(self::TYPE)]
#[AsEventHandler(self::CELL_TYPE)]
final readonly class ResourceReadHandler implements EventHandler
{
    public const string TYPE = 'audit.resource.read.v1';
    public const string CELL_TYPE = 'audit.cell-resource.read.v1';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $data = $event->data;
        $tier = AuditEventEntries::text($event, $data, 'tier');
        $filter = $data->filter ?? null;
        $read = ['route' => AuditEventEntries::text($event, $data, 'route')];
        if ($filter instanceof stdClass && [] !== (array) $filter) {
            $read['filter'] = (array) $filter;
        }

        $this->entries->record(
            $event,
            match ($tier) {
                'sensitive' => AuditAction::SensitiveRead,
                'standard' => AuditAction::Read,
                default => throw AuditEventEntries::unprocessable($event, sprintf('its tier %s is unknown', $tier)),
            },
            AuditEventEntries::text($event, $data, 'resourceType'),
            isset($data->resourceId) ? Uuid::fromString(AuditEventEntries::text($event, $data, 'resourceId')) : null,
            [],
            [...$read, 'count' => $data->count ?? 0, 'ids' => $data->ids ?? []],
        );
    }
}

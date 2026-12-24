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
 * Records each data change of the audit topic in the audit log of its tenant or of the cell, as the audit service.
 */
#[AsEventHandler(self::TYPE)]
#[AsEventHandler(self::CELL_TYPE)]
final readonly class DataChangedHandler implements EventHandler
{
    public const string TYPE = 'audit.data.changed.v1';
    public const string CELL_TYPE = 'audit.cell-data.changed.v1';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $data = $event->data;
        $this->entries->record(
            $event,
            AuditAction::from(AuditEventEntries::text($event, $data, 'action')),
            AuditEventEntries::text($event, $data, 'resourceType'),
            Uuid::fromString(AuditEventEntries::text($event, $data, 'resourceId')),
            self::values($event, $data, 'before'),
            self::values($event, $data, 'after'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(ConsumedEvent $event, stdClass $data, string $field): array
    {
        $values = $data->{$field} ?? null;
        if (!$values instanceof stdClass) {
            throw AuditEventEntries::unprocessable($event, sprintf('its %s is no object', $field));
        }
        $fields = [];
        foreach (get_object_vars($values) as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }
}

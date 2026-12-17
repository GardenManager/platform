<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Application\Command\RecordAuditEntryCommand;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Exception\AuditEntryAlreadyRecorded;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventAlreadyProcessed;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use stdClass;
use Symfony\Component\Uid\Uuid;

/**
 * Records each data change of the audit topic in the audit log of its tenant, as the audit service. An event whose
 * entry the log holds already, as when it comes again after the inbox forgot it, counts as processed before.
 */
#[AsEventHandler(self::TYPE)]
final readonly class DataChangedHandler implements EventHandler
{
    public const string TYPE = 'audit.data.changed.v1';
    public const string SERVICE = 'audit';

    public function __construct(
        private CommandBus $commands,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $tenantId = $event->tenantId ?? throw self::unprocessable($event, 'it has no tenant');
        $occurredAt = $event->time ?? throw self::unprocessable($event, 'it has no time');
        $data = $event->data;

        $command = new RecordAuditEntryCommand(
            Principal::service(self::SERVICE),
            $tenantId,
            $event->id,
            $occurredAt,
            $event->actor,
            $event->onBehalfOf,
            AuditAction::from(self::text($event, $data, 'action')),
            self::text($event, $data, 'resourceType'),
            Uuid::fromString(self::text($event, $data, 'resourceId')),
            self::values($event, $data, 'before'),
            self::values($event, $data, 'after'),
            // The trace id of 00-<trace id>-<span id>-<flags>, which the envelope checks.
            substr($event->traceparent, 3, 32),
        );

        try {
            $this->commands->dispatch($command);
        } catch (AuditEntryAlreadyRecorded $recorded) {
            throw new EventAlreadyProcessed($recorded->getMessage(), 0, $recorded);
        }
    }

    private static function text(ConsumedEvent $event, stdClass $data, string $field): string
    {
        $value = $data->{$field} ?? null;

        return is_string($value) ? $value : throw self::unprocessable($event, sprintf('its %s is no string', $field));
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(ConsumedEvent $event, stdClass $data, string $field): array
    {
        $values = $data->{$field} ?? null;
        if (!$values instanceof stdClass) {
            throw self::unprocessable($event, sprintf('its %s is no object', $field));
        }
        $fields = [];
        foreach (get_object_vars($values) as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }

    /**
     * The schema of the type refuses such an event before it reaches the handler.
     */
    private static function unprocessable(ConsumedEvent $event, string $reason): UnprocessableEvent
    {
        return new UnprocessableEvent(sprintf('The audit event %s cannot be recorded: %s.', $event->id, $reason));
    }
}

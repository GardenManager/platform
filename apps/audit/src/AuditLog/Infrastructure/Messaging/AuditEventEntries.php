<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Application\Command\RecordAuditEntryCommand;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Exception\AuditEntryAlreadyRecorded;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventAlreadyProcessed;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use stdClass;
use Symfony\Component\Uid\Uuid;

/**
 * Records an audit event as the entry of its tenant, as the audit service, with the actor, the time and the trace of
 * its envelope. An event whose entry the log holds already, as when it comes again after the inbox forgot it, counts
 * as processed before.
 */
final readonly class AuditEventEntries
{
    public const string SERVICE = 'audit';

    public function __construct(
        private CommandBus $commands,
    ) {}

    /**
     * @param Uuid|null            $resourceId the one resource, null for the read of a list
     * @param array<string, mixed> $before     the values before, empty for none
     * @param array<string, mixed> $after      the values after, empty for none
     */
    public function record(ConsumedEvent $event, AuditAction $action, string $resourceType, ?Uuid $resourceId, array $before, array $after): void
    {
        $command = new RecordAuditEntryCommand(
            Principal::service(self::SERVICE),
            $event->tenantId ?? throw self::unprocessable($event, 'it has no tenant'),
            $event->id,
            $event->time ?? throw self::unprocessable($event, 'it has no time'),
            $event->actor,
            $event->onBehalfOf,
            $action,
            $resourceType,
            $resourceId,
            $before,
            $after,
            // The trace id of 00-<trace id>-<span id>-<flags>, which the envelope checks.
            substr($event->traceparent, 3, 32),
        );

        try {
            $this->commands->dispatch($command);
        } catch (AuditEntryAlreadyRecorded $recorded) {
            throw new EventAlreadyProcessed($recorded->getMessage(), 0, $recorded);
        }
    }

    public static function text(ConsumedEvent $event, stdClass $data, string $field): string
    {
        $value = $data->{$field} ?? null;

        return is_string($value) ? $value : throw self::unprocessable($event, sprintf('its %s is no string', $field));
    }

    /**
     * The resource of the object of the authorization model in the field $field.
     */
    public static function objectOf(ConsumedEvent $event, stdClass $data, string $field): AuthorizationObject
    {
        $object = self::text($event, $data, $field);

        return AuthorizationObject::parse($object) ?? throw self::unprocessable($event, sprintf('its %s %s is no object of a type of the authorization model', $field, $object));
    }

    /**
     * The schema of the type refuses most such events before they reach the handler.
     */
    public static function unprocessable(ConsumedEvent $event, string $reason): UnprocessableEvent
    {
        return new UnprocessableEvent(sprintf('The audit event %s cannot be recorded: %s.', $event->id, $reason));
    }
}

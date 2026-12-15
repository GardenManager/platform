<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordAuditEntryCommandHandler
{
    public function __construct(
        private AuditEntryRepository $entries,
    ) {}

    public function __invoke(RecordAuditEntryCommand $command): void
    {
        $this->entries->add(AuditEntry::record(
            $command->tenantId,
            AuditEntry::newId(),
            $command->sourceEventId,
            $command->occurredAt,
            $command->actor,
            $command->onBehalfOf,
            $command->action,
            $command->resourceType,
            $command->resourceId,
            $command->before,
            $command->after,
            $command->traceId,
        ));
    }
}

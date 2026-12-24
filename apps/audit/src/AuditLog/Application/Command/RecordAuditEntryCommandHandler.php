<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Entity\CellAuditEntry;
use GardenManager\Audit\AuditLog\Domain\Exception\AuditEntryAlreadyRecorded;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\Persistence\CellAuditEntryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordAuditEntryCommandHandler
{
    public function __construct(
        private AuditEntryRepository $entries,
        private CellAuditEntryRepository $cellEntries,
    ) {}

    /**
     * @throws AuditEntryAlreadyRecorded when the log holds the entry of the source event already
     */
    public function __invoke(RecordAuditEntryCommand $command): void
    {
        $values = [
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
        ];
        $recorded = null === $command->tenantId
            ? $this->cellEntries->add(CellAuditEntry::record(CellAuditEntry::newId(), ...$values))
            : $this->entries->add(AuditEntry::record($command->tenantId, AuditEntry::newId(), ...$values));
        if (!$recorded) {
            throw AuditEntryAlreadyRecorded::ofSourceEvent($command->tenantId, $command->sourceEventId);
        }
    }
}

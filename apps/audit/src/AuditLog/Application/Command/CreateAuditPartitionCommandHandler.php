<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateAuditPartitionCommandHandler
{
    public function __construct(
        private AuditPartitionRepository $partitions,
        private ClockInterface $clock,
        private TraceContext $trace,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(CreateAuditPartitionCommand $command): void
    {
        $month = $command->month;
        $this->partitions->lockPartitions();
        if ($month->isIn($this->partitions->months($command->log))) {
            return;
        }
        $this->partitions->create($command->log, $month);
        $this->partitions->record(AuditPartitionChange::created($command->log, $month, $this->clock->now(), $this->trace->traceParent()?->traceId));
        $this->logger->notice('Created the audit log partition {partition}.', [
            'partition' => $month->partitionName($command->log),
            'month' => $month->firstDay->format('Y-m'),
        ]);
    }
}

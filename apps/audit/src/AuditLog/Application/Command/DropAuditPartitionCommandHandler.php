<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use DomainException;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DropAuditPartitionCommandHandler
{
    public function __construct(
        private AuditPartitionRepository $partitions,
        private ClockInterface $clock,
        private TraceContext $trace,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(DropAuditPartitionCommand $command): void
    {
        $month = $command->month;
        $now = $this->clock->now();
        if (!$command->retention->expires($month, $now)) {
            throw new DomainException(sprintf('The partition %s holds entries younger than %d months.', $month->partitionName($command->log), $command->retention->months));
        }
        $this->partitions->lockPartitions();
        if (!$month->isIn($this->partitions->months($command->log))) {
            return;
        }
        $this->partitions->drop($command->log, $month);
        $this->partitions->record(AuditPartitionChange::dropped($command->log, $month, $command->retention, $now, $this->trace->traceParent()?->traceId));
        $this->logger->notice('Dropped the audit log partition {partition}, past the retention of {retention_months} months.', [
            'partition' => $month->partitionName($command->log),
            'month' => $month->firstDay->format('Y-m'),
            'retention_months' => $command->retention->months,
        ]);
    }
}

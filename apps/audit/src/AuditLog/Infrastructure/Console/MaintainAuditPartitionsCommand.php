<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Console;

use GardenManager\Audit\AuditLog\Application\Command\CreateAuditPartitionCommand;
use GardenManager\Audit\AuditLog\Application\Command\DropAuditPartitionCommand;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditPartitionsQuery;
use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionCoverage;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionPolicy;
use GardenManager\Audit\AuditLog\Infrastructure\Observability\AuditPartitionMetrics;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use InvalidArgumentException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Keeps a partition of each audit log, that of the tenants and that of the cell, for the current month, the next ones and
 * every month since its oldest partition within the retention, and drops the partitions of the months past the retention,
 * each change in a transaction of its own; runs on the connection of the owner of the logs. Records in its metrics how
 * far the partitions of both logs reach, also in a dry run. The retention comes from its setting only.
 */
#[AsCommand(name: 'audit:partitions:maintain', description: 'Create the partitions of the next months of the audit logs and drop those past the retention.')]
final readonly class MaintainAuditPartitionsCommand
{
    public function __construct(
        private TenantTransaction $transaction,
        private CommandBus $commands,
        private QueryBus $queries,
        private ClockInterface $clock,
        private AuditPartitionMetrics $metrics,
        private LoggerInterface $logger,
        private PartitionSettings $settings,
    ) {}

    public function __invoke(
        OutputInterface $output,
        #[Option('List the partitions that would be created and dropped, and change nothing.')]
        bool $dryRun = false,
        #[Option('The months after the current one that get a partition, instead of ' . PartitionSettings::AHEAD_VARIABLE . '.')]
        ?string $monthsAhead = null,
    ): int {
        try {
            $policy = $this->settings->policyWithMonthsAhead($monthsAhead);
        } catch (InvalidArgumentException $invalid) {
            $this->refuse($output, $invalid->getMessage());

            return Command::FAILURE;
        }

        $span = Globals::tracerProvider()->getTracer('garden-manager/audit-partitions')->spanBuilder('audit:partitions:maintain')->startSpan();
        $scope = $span->activate();
        try {
            $succeeded = $this->maintain($policy, $dryRun, $output);
            if (!$succeeded) {
                $span->setStatus(StatusCode::STATUS_ERROR);
            }

            return $succeeded ? Command::SUCCESS : Command::FAILURE;
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }
    }

    private function maintain(PartitionPolicy $policy, bool $dryRun, OutputInterface $output): bool
    {
        $partitions = $this->partitions();
        if (!$partitions->mayChange) {
            $this->refuse($output, 'The partitions of the audit log are changed by its owner role only; connect as that role.');

            return false;
        }
        $succeeded = $inPlace = true;
        foreach (PartitionedLog::cases() as $log) {
            $plan = $policy->plan($partitions->months($log), $this->clock->now());
            $inPlace = $inPlace && $plan->isEmpty();
            foreach ($plan->create as $month) {
                $succeeded = $this->change($log, $month, 'create', $dryRun, $output, new CreateAuditPartitionCommand(self::principal(), $log, $month)) && $succeeded;
            }
            foreach ($plan->drop as $month) {
                $succeeded = $this->change($log, $month, 'drop', $dryRun, $output, new DropAuditPartitionCommand(self::principal(), $log, $month, $policy->retention)) && $succeeded;
            }
        }
        if ($inPlace) {
            $output->writeln('Every partition is in place, and none is past the retention.');
        }

        $reached = $dryRun ? $partitions : $this->partitions();
        $now = $this->clock->now();
        $this->metrics->record(PartitionCoverage::ofAll(PartitionCoverage::of($reached->tenants, $now), PartitionCoverage::of($reached->cell, $now)));

        return $succeeded;
    }

    private function change(PartitionedLog $log, PartitionMonth $month, string $verb, bool $dryRun, OutputInterface $output, CreateAuditPartitionCommand|DropAuditPartitionCommand $command): bool
    {
        if ($dryRun) {
            $output->writeln(sprintf('Would %s %s.', $verb, $month->partitionName($log)));

            return true;
        }
        try {
            $this->transaction->run(fn() => $this->commands->dispatch($command));
        } catch (Throwable $failure) {
            $this->logger->error('The audit log partition {partition} could not be changed; the next run tries again.', [
                'partition' => $month->partitionName($log),
                'exception' => $failure,
            ]);
            self::errors($output)->writeln(sprintf('Failed to %s %s: %s', $verb, $month->partitionName($log), $failure->getMessage()));

            return false;
        }
        $output->writeln(sprintf('%s %s.', 'create' === $verb ? 'Created' : 'Dropped', $month->partitionName($log)));

        return true;
    }

    private function partitions(): AuditPartitionsView
    {
        return $this->transaction->run(fn(): AuditPartitionsView => $this->queries->ask(new ListAuditPartitionsQuery(self::principal())), readOnly: true);
    }

    private function refuse(OutputInterface $output, string $reason): void
    {
        $this->logger->error('The partition job refused to run: {reason}', ['reason' => $reason]);
        self::errors($output)->writeln($reason);
    }

    private static function errors(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    private static function principal(): Principal
    {
        return Principal::service('audit');
    }
}

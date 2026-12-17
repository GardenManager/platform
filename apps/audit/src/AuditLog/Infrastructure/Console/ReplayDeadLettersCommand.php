<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Console;

use GardenManager\Audit\AuditLog\Application\Query\ListAuditPartitionsQuery;
use GardenManager\Audit\AuditLog\Application\View\AuditPartitionsView;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\MissingPartitionSelector;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterReplay;
use GardenManager\Platform\Messaging\DeadLetter\ReplayFailed;
use GardenManager\Platform\Persistence\TenantTransaction;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Sends the audit events that were dead-lettered for a month without a partition back to their topic once the month
 * has one, within the retention, and leaves every other dead letter. It reads the partitions once per run, with the
 * settings of the partition job, and creates none.
 */
#[AsCommand(name: 'audit:dead-letters:replay', description: 'Replay the audit events dead-lettered for a month without a partition once the month has one.')]
final readonly class ReplayDeadLettersCommand
{
    public function __construct(
        private PartitionSettings $settings,
        private TenantTransaction $transaction,
        private QueryBus $queries,
        private DeadLetterReplay $replay,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(OutputInterface $output): int
    {
        try {
            $policy = $this->settings->policy();
        } catch (InvalidArgumentException $invalid) {
            $this->fail($output, 'The replay of the audit dead letters refused to run: {reason}', $invalid->getMessage());

            return Command::FAILURE;
        }
        $months = $this->transaction->run(fn(): AuditPartitionsView => $this->queries->ask(new ListAuditPartitionsQuery(Principal::service('audit'))), readOnly: true)->months;
        try {
            $report = $this->replay->run(new MissingPartitionSelector($policy, $months, $this->clock->now(), $this->logger));
        } catch (ReplayFailed $failed) {
            $this->fail($output, 'The replay of the audit dead letters failed; its next run goes on from the last record it committed: {reason}', $failed->getMessage());

            return Command::FAILURE;
        }
        $output->writeln(sprintf('Replayed %d, left %d and kept %d waiting.', $report->replayed, $report->left, $report->waiting));

        return Command::SUCCESS;
    }

    private function fail(OutputInterface $output, string $message, string $reason): void
    {
        $this->logger->error($message, ['reason' => $reason]);
        ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln($reason);
    }
}

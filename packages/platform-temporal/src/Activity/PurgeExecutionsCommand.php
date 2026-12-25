<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeExecutionsCommand extends Command
{
    public const string NAME = 'activities:purge';
    public const string DESCRIPTION = 'Deletes the records of activities past the retention, of every tenant';

    public function __construct(
        private readonly ExpiredExecutions $executions,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTION);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $purged = $this->executions->purge();
        $this->logger->info('Deleted {count} expired records of activities.', ['count' => $purged]);
        $output->writeln(sprintf('Deleted %d expired records of activities.', $purged));

        return self::SUCCESS;
    }
}

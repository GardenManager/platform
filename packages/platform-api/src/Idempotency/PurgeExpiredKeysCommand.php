<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeExpiredKeysCommand extends Command
{
    public const string NAME = 'idempotency:purge';
    public const string DESCRIPTION = 'Deletes the idempotency keys past the retention, of every tenant';

    public function __construct(
        private readonly ExpiredKeys $keys,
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
        $purged = $this->keys->purge();
        $this->logger->info('Deleted {count} expired idempotency keys.', ['count' => $purged]);
        $output->writeln(sprintf('Deleted %d expired idempotency keys.', $purged));

        return self::SUCCESS;
    }
}

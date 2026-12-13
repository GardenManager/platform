<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs a statement on the tenant connection outside a transaction and prints its result.
 */
final class ProbeCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $reached = $this->connection->fetchOne("SELECT 'reached'");
        $output->write(is_string($reached) ? $reached : '');

        return self::SUCCESS;
    }
}

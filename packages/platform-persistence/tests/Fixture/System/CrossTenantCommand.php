<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A cross-tenant job, which may use the system connection.
 */
final class CrossTenantCommand extends Command
{
    public function __construct(
        private readonly SystemConnection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->write(var_export($this->connection->fetchOne('SELECT 1'), true));

        return self::SUCCESS;
    }
}

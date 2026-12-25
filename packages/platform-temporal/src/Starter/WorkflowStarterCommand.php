<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The worker of the starter: it runs until SIGTERM or SIGINT, then finishes the start in progress and exits.
 */
final class WorkflowStarterCommand extends Command implements SignalableCommandInterface
{
    public const string NAME = 'workflows:start-pending';
    public const string DESCRIPTION = 'Starts the workflows that the commands of this service asked for while it leads, until SIGTERM';

    public function __construct(private readonly WorkflowStarter $starter)
    {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTION);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->starter->run();

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return [SIGTERM, SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->starter->stop();

        return false;
    }
}

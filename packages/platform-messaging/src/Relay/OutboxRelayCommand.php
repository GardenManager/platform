<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The worker of the outbox relay: it runs until SIGTERM or SIGINT, then waits for the reports of what it sent and exits.
 */
final class OutboxRelayCommand extends Command implements SignalableCommandInterface
{
    public const string NAME = 'outbox:relay';
    public const string DESCRIPTION = 'Publishes the outbox of this service to Kafka while it leads, until SIGTERM';

    public function __construct(private readonly Relay $relay)
    {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTION);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->relay->run();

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
        $this->relay->stop();

        return false;
    }
}

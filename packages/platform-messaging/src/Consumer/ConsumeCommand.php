<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The worker of the event consumer: it runs until SIGTERM or SIGINT, finishes and commits the record in process, and
 * leaves its group.
 */
final class ConsumeCommand extends Command implements SignalableCommandInterface
{
    public const string NAME = 'events:consume';
    public const string DESCRIPTION = 'Consumes the events of the topics of this service and runs their handlers, until SIGTERM';

    public function __construct(private readonly Consumer $consumer)
    {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTION);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->consumer->run();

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
        $this->consumer->stop();

        return false;
    }
}

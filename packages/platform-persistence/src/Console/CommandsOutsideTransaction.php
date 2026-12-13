<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Console;

use GardenManager\Platform\Persistence\Dbal\TransactionGuard;
use Symfony\Component\Console\Event\ConsoleCommandEvent;

/**
 * Lifts the guard of the tenant connection for the process of a listed command, such as a schema tool that manages
 * its transactions itself. A name ending in * lists every command it begins.
 */
final readonly class CommandsOutsideTransaction
{
    /**
     * @param array<string, string> $commands reasons by command name or name prefix ending in *
     */
    public function __construct(
        private TransactionGuard $guard,
        private array $commands,
    ) {}

    public function __invoke(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();
        if (null === $name) {
            return;
        }
        $reason = $this->reason($name);
        if (null !== $reason) {
            $this->guard->exempt(sprintf('The command "%s"', $name), $reason);
        }
    }

    private function reason(string $command): ?string
    {
        foreach ($this->commands as $pattern => $reason) {
            if ($pattern === $command || (str_ends_with($pattern, '*') && str_starts_with($command, substr($pattern, 0, -1)))) {
                return $reason;
            }
        }

        return null;
    }
}

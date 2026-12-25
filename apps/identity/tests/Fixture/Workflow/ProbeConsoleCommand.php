<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use OpenTelemetry\API\Globals;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Ulid;

/**
 * Dispatches the probe command outside every tenant, as a command that creates a tenant runs, and prints its trace id
 * and the id of each probe. Dev and test environments only.
 */
#[AsCommand(name: 'probe:workflow-start', description: 'Asks for workflows of make test-workflow-start.')]
final readonly class ProbeConsoleCommand
{
    public function __construct(
        private TenantTransaction $transaction,
        private CommandBus $commands,
    ) {}

    public function __invoke(
        OutputInterface $output,
        #[Argument('How many probes, each in a transaction of its own.')]
        int $probes = 1,
        #[Option('How often each asks for its workflow.')]
        int $starts = 1,
        #[Option('Whether the handler throws.')]
        bool $fail = false,
        #[Option('The probe to use again.')]
        string $probe = '',
    ): int {
        $span = Globals::tracerProvider()->getTracer('garden-manager/workflow-probe')->spanBuilder('probe:workflow-start')->startSpan();
        $scope = $span->activate();
        try {
            $output->writeln($span->getContext()->getTraceId());
            for ($i = 0; $i < $probes; ++$i) {
                $id = '' === $probe ? new Ulid() : Ulid::fromString($probe);
                $output->writeln($id->toBase32());
                $this->transaction->run(fn() => $this->commands->dispatch(new ProbeCommand(Principal::service('identity'), new Ulid(), $id, $starts, $fail)));
            }
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }

        return Command::SUCCESS;
    }
}

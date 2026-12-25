<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\SignUpCommand;
use GardenManager\Identity\User\Application\Command\ProvisionUserCommand;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use OpenTelemetry\API\Globals;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Signs a new user up as POST /v1/me/sign-up does, for make test-tenant-provisioning, and prints the trace id, the
 * principal id and the ids of the organization and the tenant. Dev and test environments only.
 */
#[AsCommand(name: 'probe:sign-up', description: 'Sign a new user up, whose tenant a workflow provisions.')]
final readonly class SignUpConsoleCommand
{
    public function __construct(
        private TenantTransaction $transaction,
        private CommandBus $commands,
    ) {}

    public function __invoke(OutputInterface $output, #[Argument('The name of the user, the organization and the tenant.')] string $name): int
    {
        $user = Uuid::v5(Uuid::v4(), $name);
        [$organization, $tenant] = [new Ulid(), new Ulid()];
        $span = Globals::tracerProvider()->getTracer('garden-manager/workflow-probe')->spanBuilder('probe:sign-up')->startSpan();
        $scope = $span->activate();
        try {
            $this->transaction->run(fn() => $this->commands->dispatch(new ProvisionUserCommand(Principal::user($user), $name, null)));
            $this->transaction->run(fn() => $this->commands->dispatch(new SignUpCommand(Principal::user($user), $organization, $tenant, $name, true)));
            $output->writeln(implode(' ', [$span->getContext()->getTraceId(), $user->toRfc4122(), $organization->toBase32(), $tenant->toBase32()]));
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Identity\Tenancy\Application\Command\DeleteAnyTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\ResumeTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\SuspendTenantCommand;
use GardenManager\Identity\Tenancy\Application\Query\GetCellTenantQuery;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\OperatedTenant;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use InvalidArgumentException;
use OpenTelemetry\API\Globals;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Suspends, resumes or deletes a tenant as the endpoints of the operator do, for make test-tenant-lifecycle. It makes the user the
 * operator of the cell in OpenFGA first, which the reconcile takes back, since no row says so. Prints the trace id.
 */
#[AsCommand(name: 'probe:operate-tenant', description: 'Suspend, resume or delete a tenant as an operator of the cell.')]
final readonly class OperateTenantConsoleCommand
{
    public function __construct(
        private OperatedTenant $tenant,
        private OpenFgaClient $openFga,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function __invoke(OutputInterface $output, #[Argument('The principal id of the operator.')] string $operator, #[Argument('suspend, resume or delete.')] string $action, #[Argument('The id of the tenant.')] string $tenant): int
    {
        $cell = Uuid::fromString($this->cellNamespace);
        $principal = Principal::user(Uuid::fromString($operator));
        $tenantId = Ulid::fromString($tenant);
        $this->openFga->write([new TupleKey((string) $principal, 'operator', (string) new ObjectReference('cell', $cell))]);
        $span = Globals::tracerProvider()->getTracer('garden-manager/workflow-probe')->spanBuilder('probe:operate-tenant')->startSpan();
        $scope = $span->activate();
        try {
            $this->tenant->dispatch($tenantId, match ($action) {
                'suspend' => new SuspendTenantCommand($principal, $cell, $tenantId),
                'resume' => new ResumeTenantCommand($principal, $cell, $tenantId),
                'delete' => new DeleteAnyTenantCommand($principal, $cell, $tenantId, $this->tenant->ask($tenantId, new GetCellTenantQuery($principal, $cell, $tenantId))->name),
                default => throw new InvalidArgumentException('There is no such action.'),
            });
            $output->writeln($span->getContext()->getTraceId());
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }

        return Command::SUCCESS;
    }
}

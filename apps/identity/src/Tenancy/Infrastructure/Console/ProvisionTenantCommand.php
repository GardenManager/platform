<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Console;

use GardenManager\Identity\Tenancy\Application\Command\RestartTenantProvisioningCommand;
use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Starts the provisioning of a tenant again that failed, for an operator who removed the cause; with --take-over one that
 * no run provisions any more. A run that goes on all the same changes nothing from then on.
 */
#[AsCommand(name: 'identity:tenant:provision', description: 'Provision a tenant again whose provisioning failed.')]
final readonly class ProvisionTenantCommand
{
    public function __construct(
        private TenantContext $context,
        private TenantTransaction $transaction,
        private CommandBus $commands,
    ) {}

    public function __invoke(OutputInterface $output, #[Argument('The id of the tenant, a ULID.')] string $tenant, #[Option('Provision a tenant that is still provisioning, whose run was terminated or lost.')] bool $takeOver = false): int
    {
        if (!Ulid::isValid($tenant, Ulid::FORMAT_BASE_32)) {
            $output->writeln('The id of a tenant is a ULID.');

            return Command::FAILURE;
        }
        $tenantId = Ulid::fromString($tenant);
        // The events of the command and the workflow it asks for need a trace.
        $span = Globals::tracerProvider()->getTracer('garden-manager/identity-tenant')->spanBuilder('identity:tenant:provision')->startSpan();
        $scope = $span->activate();
        $this->context->enter($tenantId);
        try {
            $this->transaction->run(fn() => $this->commands->dispatch(new RestartTenantProvisioningCommand(Principal::service('identity'), $tenantId, $takeOver)));
        } catch (ProblemException $refusal) {
            $span->setStatus(StatusCode::STATUS_ERROR, $refusal->getMessage());
            $output->writeln($refusal->getMessage());

            return Command::FAILURE;
        } catch (Throwable $failure) {
            $span->setStatus(StatusCode::STATUS_ERROR, $failure->getMessage());

            throw $failure;
        } finally {
            $this->context->reset();
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }
        $output->writeln(sprintf('Tenant %s is being provisioned again.', $tenantId));

        return Command::SUCCESS;
    }
}

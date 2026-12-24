<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Console;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use GardenManager\Identity\Tenancy\Application\Command\IssueBootstrapTokenCommand;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[AsCommand(name: 'identity:cell:bootstrap', description: 'Fix the cell namespace and issue the first operator token.')]
final readonly class BootstrapCellCommand
{
    public function __construct(
        private TenantTransaction $transaction,
        private CommandBus $commands,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function __invoke(OutputInterface $output, #[Option('Replace an expired, unredeemed token.')] bool $reissue = false): int
    {
        if ($output->isQuiet() || $output->isSilent()) {
            return Command::FAILURE;
        }
        $namespace = match (true) {
            '' === $this->cellNamespace => Uuid::v4(),
            Uuid::isValid($this->cellNamespace, Uuid::FORMAT_RFC_4122) => Uuid::fromString($this->cellNamespace),
            default => null,
        };
        if (null === $namespace || $namespace instanceof NilUuid) {
            $output->writeln('CELL_NAMESPACE must be a non-nil UUID.');

            return Command::FAILURE;
        }

        $token = bin2hex(random_bytes(32));
        $command = new IssueBootstrapTokenCommand(Principal::service('cell-bootstrap'), $namespace, hash('sha256', $token), $reissue);
        // The audit events of the command need a trace.
        $span = Globals::tracerProvider()->getTracer('garden-manager/cell-bootstrap')->spanBuilder('identity:cell:bootstrap')->startSpan();
        $scope = $span->activate();
        try {
            $this->transaction->run(fn() => $this->commands->dispatch($command));
        } catch (DomainException $failure) {
            $span->setStatus(StatusCode::STATUS_ERROR, $failure->getMessage());
            $output->writeln($failure->getMessage());

            return Command::FAILURE;
        } catch (UniqueConstraintViolationException) {
            $span->setStatus(StatusCode::STATUS_ERROR, 'Another job already initialized this cell.');
            $output->writeln('Another job already initialized this cell.');

            return Command::FAILURE;
        } catch (Throwable $failure) {
            // Its message may quote the row, which holds the hash of the token.
            $span->setStatus(StatusCode::STATUS_ERROR, $failure::class);

            throw $failure;
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }

        $output->writeln('CELL_NAMESPACE=' . $namespace->toRfc4122());
        $output->writeln($token);

        return Command::SUCCESS;
    }
}

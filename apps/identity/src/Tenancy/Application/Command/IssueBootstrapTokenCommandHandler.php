<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use DomainException;
use GardenManager\Identity\Tenancy\Domain\Entity\BootstrapAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class IssueBootstrapTokenCommandHandler
{
    public function __construct(
        private CellBootstrapRepository $cells,
        private ClockInterface $clock,
        private TraceContext $trace,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function __invoke(IssueBootstrapTokenCommand $command): void
    {
        if (!$command->principal->equals(Principal::service('cell-bootstrap'))) {
            throw new DomainException('Only the cell bootstrap job can issue a token.');
        }
        $cell = $this->cells->lock();
        if ('' === $this->cellNamespace) {
            if (null !== $cell || !$this->cells->isEmptyCell()) {
                throw new DomainException('Set the original CELL_NAMESPACE. Only an empty cell can generate one.');
            }
        } elseif (!$command->cellNamespace->equals(Uuid::fromString($this->cellNamespace))) {
            throw new DomainException('The namespace must match CELL_NAMESPACE.');
        }

        $now = $this->clock->now();
        if (null === $cell) {
            if ($command->reissue) {
                throw new DomainException('There is no bootstrap token to reissue.');
            }
            $cell = CellBootstrap::issue($command->cellNamespace, $command->tokenHash, $now);
        } else {
            $cell->reissue($command->cellNamespace, $command->tokenHash, $now, $command->reissue);
        }
        $this->cells->save($cell, BootstrapAudit::issued($now, $command->reissue, $this->trace->traceParent()?->traceId));
    }
}

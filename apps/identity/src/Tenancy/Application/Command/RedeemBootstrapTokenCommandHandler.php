<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\BootstrapAudit;
use GardenManager\Identity\Tenancy\Domain\Exception\InvalidBootstrapToken;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RedeemBootstrapTokenCommandHandler
{
    public function __construct(
        private CellBootstrapRepository $cells,
        private QueryBus $queries,
        private ClockInterface $clock,
        private TraceContext $trace,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function __invoke(RedeemBootstrapTokenCommand $command): void
    {
        $user = $this->queries->ask(new GetCurrentUserQuery($command->principal));
        $cell = $this->cells->lock() ?? throw new InvalidBootstrapToken();
        $now = $this->clock->now();
        $cell->redeem(Uuid::fromString($this->cellNamespace), $command->tokenHash, $user->principalId, $now);
        $this->cells->save($cell, BootstrapAudit::redeemed($now, $user->principalId, $this->trace->traceParent()?->traceId));
    }
}

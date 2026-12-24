<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\InvalidBootstrapToken;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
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
        private TenancyEvents $events,
        private PermissionAudit $audit,
        private TenancyAccess $access,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    /**
     * Makes the user, whose record has to exist, the operator of the cell, and grants the access once the transaction
     * commits.
     */
    public function __invoke(RedeemBootstrapTokenCommand $command): void
    {
        $user = $this->queries->ask(new GetCurrentUserQuery($command->principal));
        $cell = $this->cells->lock() ?? throw new InvalidBootstrapToken();
        $cell->redeem(Uuid::fromString($this->cellNamespace), $command->tokenHash, $user->principalId, $this->clock->now());
        $this->cells->save($cell);
        $this->events->cellOperatorGranted($cell);
        $this->audit->cellOperatorGranted($cell);
        $this->access->grantAfterCommit($cell);
    }
}

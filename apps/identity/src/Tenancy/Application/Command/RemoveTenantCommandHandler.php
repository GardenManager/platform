<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Application\TenantAnswers;
use GardenManager\Identity\Tenancy\Application\TenantData;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveTenantCommandHandler
{
    public function __construct(
        private TenantInRun $inRun,
        private TenantRepository $tenants,
        private TenantData $data,
        private TenantAnswers $answers,
        private TenancyEvents $events,
    ) {}

    /**
     * Also removes what a command wrote after the last batch, which began before the tenant was being deleted. A tenant that
     * is gone was removed by an earlier attempt or another run, which leaves nothing to do. Other services learn of the
     * deletion only when they learned of the tenant by its activation.
     *
     * @throws TenantNotInRun
     */
    public function __invoke(RemoveTenantCommand $command): void
    {
        if (null === $this->tenants->findForUpdate($command->tenantId)) {
            return;
        }
        $tenant = $this->inRun->lock($command->tenantId, $command->run, TenantStatus::Deleting);
        $this->data->remove($tenant, RemoveTenantDataCommand::BATCH);
        $this->answers->forgetOf($command->tenantId);
        if ($tenant->wasEverActive()) {
            $this->events->tenantDeleted($tenant);
        }
        $this->tenants->remove($tenant);
    }
}

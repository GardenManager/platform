<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * An activity whose command writes to the outbox. Dev and test environments only.
 */
#[ActivityInterface(prefix: 'start-probe.')]
final readonly class ProbeActivity
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private CommandBus $commands,
    ) {}

    /**
     * @return string the id of the probe
     */
    #[ActivityMethod(name: 'record')]
    public function record(string $tenantId, string $probeId): string
    {
        $tenant = Ulid::fromString($tenantId);
        $this->tenants->enter($tenant);
        $this->transaction->run(fn() => $this->commands->dispatch(new RecordProbeCommand(Principal::service('identity'), $tenant, Ulid::fromString($probeId))));

        return $probeId;
    }
}

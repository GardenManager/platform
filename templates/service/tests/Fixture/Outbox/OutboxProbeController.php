<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

final readonly class OutboxProbeController
{
    public function __invoke(CommandBus $bus, TenantContext $tenant, CurrentPrincipal $actor): Response
    {
        $id = new Ulid();
        $bus->dispatch(new WriteSampleCommand($actor->get(), $tenant->tenantId(), $id));

        return new Response($id->toRfc4122());
    }
}

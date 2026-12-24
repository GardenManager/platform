<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

/**
 * Writes a sample and its event; with the query parameter reason, the event carries a reason of that many bytes.
 */
#[RouteAudit(AuditClassification::NotAudited, reason: 'A probe of the checks.')]
final readonly class OutboxProbeController
{
    public function __invoke(Request $request, CommandBus $bus, TenantContext $tenant, CurrentPrincipal $actor): Response
    {
        $id = new Ulid();
        $reason = $request->query->has('reason') ? str_repeat('x', max(0, $request->query->getInt('reason'))) : null;
        $bus->dispatch(new WriteSampleCommand($actor->get(), $tenant->tenantId(), $id, reason: $reason));

        return new Response($id->toRfc4122());
    }
}

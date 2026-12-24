<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Records the sensitive read of the current request in the outbox, in the open tenant transaction. ReadRecorder calls
 * it for every route with a request transaction; a handler that opens the transaction of its route itself calls it
 * inside that transaction. A read outside every tenant is recorded in the audit log of the cell.
 */
final readonly class SensitiveReads
{
    private const string RECORDED = '_audit_read_recorded';

    public function __construct(
        private RequestStack $requests,
        private RouteAuditTable $routes,
        private TenantRoutePrefix $prefix,
        private TenantContext $tenants,
        private CurrentPrincipal $principal,
        private CommandBus $commands,
        private ManagerRegistry $doctrine,
    ) {}

    public function record(ReadReport $report): void
    {
        $request = $this->requests->getMainRequest() ?? throw new LogicException('A sensitive read is that of a request.');
        $audit = $this->routes->of($request->attributes->getString('_route'));
        if (AuditClassification::SensitiveRead !== $audit->classification) {
            throw new LogicException('Only a route classified as a sensitive read records one.');
        }
        // A read changes nothing, so nothing the request left in the entity manager commits with its record.
        $this->doctrine->getManager()->clear();
        $this->commands->dispatch(new RecordSensitiveReadCommand(
            $this->principal->get(),
            $this->tenants->current(),
            AuditedRead::of($request, $audit, $report, $this->prefix->variable),
        ));
        $request->attributes->set(self::RECORDED, true);
    }

    public function isRecorded(): bool
    {
        return true === $this->requests->getMainRequest()?->attributes->get(self::RECORDED);
    }
}

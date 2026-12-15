<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Enters the tenant of the event before its tenant transaction begins, so that the transaction runs under the policies
 * of that tenant, claims the event in the inbox and runs the handler in the same transaction. Afterwards it resets
 * the services, as after a request of a worker, which leaves the tenant and clears the entity manager.
 */
final readonly class TenantEventProcessor implements EventProcessor
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private InboxRepository $inbox,
        private ResetInterface $services,
    ) {}

    public function process(ConsumedEvent $event, EventHandler $handler): bool
    {
        $this->tenants->enter($event->tenantId);
        try {
            return $this->transaction->run(function () use ($event, $handler): bool {
                if (!$this->inbox->claim($event->tenantId, $event->id, $event->type)) {
                    return false;
                }
                $handler->handle($event);

                return true;
            });
        } finally {
            $this->services->reset();
        }
    }
}

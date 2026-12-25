<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Enters the tenant of the event before its tenant transaction begins, so that the transaction runs under the policies
 * of that tenant, claims the event in the inbox and runs the handler in the same transaction. A fact of the cell runs
 * outside every tenant instead. The events of the handler name the user of the event it handles. A handler that throws
 * EventAlreadyProcessed leaves the claim to commit. Afterwards it resets the services, as after a request of a worker,
 * which leaves the tenant and clears the entity manager.
 */
final readonly class TenantEventProcessor implements EventProcessor
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private InboxRepository $inbox,
        private ServedUser $servedUser,
        private ResetInterface $services,
    ) {}

    public function process(ConsumedEvent $event, EventHandler $handler): ProcessOutcome
    {
        $tenantId = $event->tenantId;
        if (null === $tenantId) {
            $this->tenants->enterTenantLess(sprintf('The event %s of the type "%s"', $event->id, $event->type), 'A fact of the cell belongs to no tenant.');
        } else {
            $this->tenants->enter($tenantId);
        }
        $this->servedUser->serve($event->user());
        try {
            return $this->transaction->run(function () use ($event, $tenantId, $handler): ProcessOutcome {
                $claimed = null === $tenantId
                    ? $this->inbox->claimTenantLess($event->id, $event->type)
                    : $this->inbox->claim($tenantId, $event->id, $event->type);
                if (!$claimed) {
                    return ProcessOutcome::HeldByInbox;
                }
                try {
                    $handler->handle($event);
                } catch (EventAlreadyProcessed) {
                    return ProcessOutcome::AlreadyProcessed;
                }

                return ProcessOutcome::Handled;
            });
        } finally {
            $this->servedUser->reset();
            $this->services->reset();
        }
    }
}

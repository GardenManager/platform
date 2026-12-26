<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Tenancy;

use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;

/**
 * Dispatches a command of a tenant-less route inside a tenant of its URL, in a transaction of its own, since row-level
 * security shows the rows of a tenant only to a transaction that began inside it. The request is outside every tenant
 * again before anything handles a failure, so that a denial is recorded in the audit log of the cell and not in that of a
 * tenant which the caller only named.
 */
final readonly class OperatedTenant
{
    public function __construct(
        private CommandBus $commands,
        private TenantContext $context,
        private TenantTransaction $transaction,
    ) {}

    public function dispatch(Ulid $tenantId, Command $command): void
    {
        $this->context->reset();
        $this->context->enter($tenantId);
        try {
            $this->transaction->run(function () use ($command): void {
                $this->commands->dispatch($command);
            });
        } finally {
            $this->context->reset();
            $this->context->enterTenantLess('The request', 'It acts on a tenant from outside of it.');
        }
    }
}

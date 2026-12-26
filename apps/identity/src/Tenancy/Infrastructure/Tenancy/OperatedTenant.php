<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Tenancy;

use Closure;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;

/**
 * Runs a command or a query of a tenant-less route inside a tenant of its URL, in a transaction of its own, since row-level
 * security shows the rows of a tenant only to a transaction that began inside it. The request is outside every tenant
 * again before anything handles a failure, so that a denial is recorded in the audit log of the cell and not in that of a
 * tenant which the caller only named.
 */
final readonly class OperatedTenant
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private TenantContext $context,
        private TenantTransaction $transaction,
    ) {}

    public function dispatch(Ulid $tenantId, Command $command): void
    {
        $this->in($tenantId, function () use ($command): null {
            $this->commands->dispatch($command);

            return null;
        });
    }

    /**
     * @template T
     *
     * @param Query<T> $query
     *
     * @return T
     */
    public function ask(Ulid $tenantId, Query $query): mixed
    {
        return $this->in($tenantId, fn(): mixed => $this->queries->ask($query), readOnly: true);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function in(Ulid $tenantId, Closure $work, bool $readOnly = false): mixed
    {
        $this->context->reset();
        $this->context->enter($tenantId);
        try {
            return $this->transaction->run($work, $readOnly);
        } finally {
            $this->context->reset();
            $this->context->enterTenantLess('The request', 'It acts on a tenant from outside of it.');
        }
    }
}

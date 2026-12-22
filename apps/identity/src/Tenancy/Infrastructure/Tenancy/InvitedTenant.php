<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Tenancy;

use GardenManager\Identity\Tenancy\Application\Query\FindInvitationTenantQuery;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;

/**
 * Takes a request of a tenant-less route into the tenant of the invitation whose token it presents. Row-level security
 * shows a tenant's rows only to a transaction that began inside it, so the route has no request transaction: a
 * transaction outside every tenant finds the tenant, and the work runs in a second one inside it, while the tenant is
 * active. The request stays in the tenant until it ends.
 */
final readonly class InvitedTenant
{
    public function __construct(
        private QueryBus $queries,
        private TenantTransaction $transaction,
        private TenantContext $context,
        private TenantStatusGate $status,
    ) {}

    /**
     * @template T
     *
     * @param callable(Ulid): T $work with the id of the tenant; it checks the invitation again, which may have changed
     *                                since the first transaction
     *
     * @return T
     */
    public function run(Principal $principal, string $tokenHash, callable $work, bool $readOnly = false): mixed
    {
        $tenantId = $this->transaction->run(fn(): Ulid => $this->queries->ask(new FindInvitationTenantQuery($principal, $tokenHash)), readOnly: true);
        $this->context->reset();
        $this->context->enter($tenantId);

        return $this->transaction->run(function () use ($tenantId, $work): mixed {
            $this->status->admit($tenantId);

            return $work($tenantId);
        }, $readOnly);
    }
}

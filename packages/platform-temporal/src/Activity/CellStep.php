<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use Closure;
use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity;

/**
 * Runs an activity as one transaction outside every tenant, whose events name the user the workflow works for. Nothing
 * records it, since a record belongs to a tenant: another attempt runs the work again, which has to find in its own rows
 * that it is done.
 */
final readonly class CellStep
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private ServedUser $servedUser,
    ) {}

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function run(UuidV5 $user, Closure $work): mixed
    {
        $this->tenants->enterTenantLess(sprintf('The activity "%s"', Activity::getInfo()->type->name), 'It works on what belongs to no tenant.');
        $this->servedUser->serve($user);

        return $this->transaction->run($work);
    }
}

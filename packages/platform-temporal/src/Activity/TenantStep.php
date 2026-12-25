<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use Closure;
use GardenManager\Platform\Messaging\Outbox\ServedUser;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;
use Temporal\Activity;

/**
 * Runs an activity as one transaction inside a tenant, whose events name the user the workflow works for. The
 * transaction also records the result, so another attempt after the work was committed returns it and does nothing.
 */
final readonly class TenantStep
{
    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private ServedUser $servedUser,
        private ExecutionRecords $executions,
    ) {}

    /**
     * @template T
     *
     * @param Closure(): T $work what a repeated attempt must not do again; its result is one the activity may have
     *
     * @return T
     */
    public function run(Ulid $tenantId, UuidV5 $user, Closure $work): mixed
    {
        $this->tenants->enter($tenantId);
        $this->servedUser->serve($user);

        return $this->transaction->run(fn(): mixed => $this->executions->once($tenantId, Activity::getInfo(), $work));
    }
}

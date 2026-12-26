<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Http;

use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use GardenManager\Platform\Tenancy\Exception\TenantSuspended;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Uid\Ulid;

/**
 * Lets a main request into its tenant only while the tenant is active; a tenant-less request passes.
 */
final readonly class TenantStatusGate
{
    /**
     * After TenantResolver, at 7, and after the request transaction of platform-persistence, at 6, in which a source
     * on the tenant connection reads the status.
     */
    public const int PRIORITY = 5;

    /** The problems of admit(). */
    public const array PROBLEMS = [TenantNotFound::class, TenantProvisioning::class, TenantProvisioningFailed::class, TenantSuspended::class, TenantDeleting::class];

    public function __construct(
        private TenantContext $context,
        private TenantStatuses $statuses,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $tenantId = $event->isMainRequest() ? $this->context->current() : null;
        if (null !== $tenantId) {
            $this->admit($tenantId);
        }
    }

    /**
     * For a request that enters a tenant other than by its route.
     *
     * @throws TenantNotFound
     * @throws TenantProvisioning
     * @throws TenantProvisioningFailed
     * @throws TenantSuspended
     * @throws TenantDeleting
     */
    public function admit(Ulid $tenantId): void
    {
        self::assertActive($tenantId, $this->statuses->status($tenantId));
    }

    /**
     * @param TenantStatus|null $status null for a tenant that does not exist
     *
     * @throws TenantNotFound
     * @throws TenantProvisioning
     * @throws TenantProvisioningFailed
     * @throws TenantSuspended
     * @throws TenantDeleting
     */
    public static function assertActive(Ulid $tenantId, ?TenantStatus $status): void
    {
        match ($status) {
            TenantStatus::Active => null,
            TenantStatus::Provisioning => throw TenantProvisioning::tenant($tenantId),
            TenantStatus::Failed => throw TenantProvisioningFailed::tenant($tenantId),
            TenantStatus::Suspended => throw TenantSuspended::tenant($tenantId),
            TenantStatus::Deleting => throw TenantDeleting::tenant($tenantId),
            null => throw TenantNotFound::tenant($tenantId),
        };
    }
}

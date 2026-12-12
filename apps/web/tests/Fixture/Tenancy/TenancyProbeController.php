<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture\Tenancy;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Answers with the tenant of the TenantContext, or with the exception that reading it threw. Test environment only.
 */
final readonly class TenancyProbeController
{
    public function __construct(
        private TenantContext $context,
    ) {}

    #[Route('/t/{tenant}/tenancy-probe', name: 'test_tenancy_probe', methods: ['GET'])]
    public function tenant(): JsonResponse
    {
        try {
            return new JsonResponse(['tenantId' => $this->context->tenantId()->toString()]);
        } catch (TenantNotAvailable $exception) {
            return new JsonResponse(['tenantId' => null, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
        }
    }

    #[Route('/tenancy-probe', name: 'test_tenancy_probe_tenant_less', methods: ['GET'])]
    #[TenantLess(reason: 'The tenancy probe of a tenant-less route.')]
    public function tenantLess(): JsonResponse
    {
        return $this->tenant();
    }
}

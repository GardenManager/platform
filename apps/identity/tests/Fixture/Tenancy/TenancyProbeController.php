<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Answers with the tenant of the TenantContext, or with the exception that reading it threw. Test environment only.
 */
#[RouteAudit(AuditClassification::NotAudited, reason: 'A probe of the checks.')]
final readonly class TenancyProbeController
{
    public function __construct(
        private TenantContext $context,
        private LoggerInterface $logger,
    ) {}

    #[Route('/v1/tenants/{tenantId}/tenancy-probe', name: 'test_tenancy_probe', methods: ['GET'])]
    public function tenant(): JsonResponse
    {
        try {
            $tenantId = $this->context->tenantId()->toString();
        } catch (TenantNotAvailable $exception) {
            return new JsonResponse(['tenantId' => null, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
        }
        $this->logger->info('The tenancy probe read its tenant.');

        return new JsonResponse(['tenantId' => $tenantId]);
    }

    #[Route('/v1/tenancy-probe', name: 'test_tenancy_probe_tenant_less', methods: ['GET'])]
    #[TenantLess(reason: 'The tenancy probe of a tenant-less route.')]
    public function tenantLess(): JsonResponse
    {
        return $this->tenant();
    }
}

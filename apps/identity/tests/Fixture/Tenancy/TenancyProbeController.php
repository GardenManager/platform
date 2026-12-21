<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Answers with the tenant of the TenantContext, or with the exception that reading it threw, and removes the
 * membership of the principal in the tenant of the URL. Test environment only.
 */
final readonly class TenancyProbeController
{
    public function __construct(
        private TenantContext $context,
        private LoggerInterface $logger,
        private CommandBus $commands,
        private CurrentPrincipal $principal,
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

    #[Route('/v1/tenants/{tenantId}/tenancy-probe/leave', name: 'test_tenancy_probe_leave', methods: ['POST'])]
    public function leave(): Response
    {
        $principal = $this->principal->get();
        $this->commands->dispatch(new RemoveMembershipProbeCommand($principal, $this->context->tenantId(), PersonalPrincipal::idOf($principal)));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}

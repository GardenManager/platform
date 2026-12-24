<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Authorization;

use GardenManager\Identity\Tenancy\Application\Query\GetTenantQuery;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Dispatches messages that require a permission on the tenant of the URL, through the buses and their permission
 * checker, and asks the voter for one, as denyAccessUnlessGranted() of a controller does. Test environment only.
 */
#[RouteAudit(AuditClassification::NotAudited, reason: 'A probe of the checks.')]
final readonly class AuthorizationProbeController
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $context,
        private AuthorizationCheckerInterface $authorization,
    ) {}

    #[Route('/v1/tenants/{tenantId}/authorization-probe/members', name: 'test_authorization_probe_members', methods: ['POST'])]
    public function manageMembers(): Response
    {
        $this->commands->dispatch(new ManageMembersProbeCommand($this->principal->get(), $this->context->tenantId()));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/v1/tenants/{tenantId}/authorization-probe/voter', name: 'test_authorization_probe_voter', methods: ['GET'])]
    public function manageMembersByTheVoter(): Response
    {
        $tenant = new ObjectReference('tenant', $this->context->tenantId());
        if (!$this->authorization->isGranted('can_manage_members', $tenant)) {
            $denial = new AccessDeniedException();
            $denial->setAttributes(['can_manage_members']);
            $denial->setSubject($tenant);

            throw $denial;
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/v1/tenants/{tenantId}/authorization-probe/tenant', name: 'test_authorization_probe_tenant', methods: ['GET'])]
    public function viewTenantTwice(): JsonResponse
    {
        $query = new GetTenantQuery($this->principal->get(), $this->context->tenantId());
        $this->queries->ask($query);

        return new JsonResponse(['name' => $this->queries->ask($query)->name]);
    }
}

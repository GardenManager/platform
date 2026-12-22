<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListInvitationsQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/invitations: a page of the invitations of the tenant of the URL, the first one or that of
 * the cursor.
 *
 * @implements ProviderInterface<InvitationsResource>
 */
final readonly class InvitationsProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): InvitationsResource
    {
        $position = IdCursor::fromParameter(InvitationsResource::LIST, $operation->getParameters()?->get('cursor', QueryParameter::class));

        return InvitationsResource::fromView($this->queries->ask(new ListInvitationsQuery($this->principal->get(), $this->tenant->tenantId(), $position?->after, $position?->before)));
    }
}

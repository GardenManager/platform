<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\Tenancy\Application\Query\ListInvitationsQuery;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * GET /v1/tenants/{tenantId}/invitations: a page of the invitations of the tenant of the URL, the first one or that of
 * the cursor, of all of them or only of the open or the closed ones.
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
        $parameters = $operation->getParameters();
        $position = IdCursor::fromParameter(InvitationsResource::LIST, $parameters?->get('cursor', QueryParameter::class));
        $state = $parameters?->get('state', QueryParameter::class)?->getValue();

        return InvitationsResource::fromView($this->queries->ask(new ListInvitationsQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            $position?->after,
            $position?->before,
            is_string($state) ? InvitationState::from($state) : null,
        )));
    }
}

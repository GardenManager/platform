<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\RevokeInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Query\GetInvitationQuery;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * POST /v1/tenants/{tenantId}/invitations/{id}/revoke: closes an open invitation of the tenant of the URL and answers it.
 *
 * @implements ProcessorInterface<mixed, InvitationResource>
 */
final readonly class RevokeInvitationProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): InvitationResource
    {
        $principal = $this->principal->get();
        $tenantId = $this->tenant->tenantId();
        $invitationId = UriVariables::ulid($uriVariables, 'id');
        $this->commands->dispatch(new RevokeInvitationCommand($principal, $tenantId, $invitationId));

        return InvitationResource::fromView($this->queries->ask(new GetInvitationQuery($principal, $tenantId, $invitationId)));
    }
}

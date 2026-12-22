<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\CreateInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Dto\CreateInvitationInput;
use GardenManager\Identity\Tenancy\Application\Query\GetInvitationQuery;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * POST /v1/tenants/{tenantId}/invitations: invites someone to the tenant of the URL and answers the invitation, without
 * its token.
 *
 * @implements ProcessorInterface<CreateInvitationInput, InvitationResource>
 */
final readonly class CreateInvitationProcessor implements ProcessorInterface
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
        $invitationId = Invitation::newId();
        $this->commands->dispatch(new CreateInvitationCommand($principal, $tenantId, $invitationId, Invitation::address($data->email)));

        return InvitationResource::fromView($this->queries->ask(new GetInvitationQuery($principal, $tenantId, $invitationId)));
    }
}

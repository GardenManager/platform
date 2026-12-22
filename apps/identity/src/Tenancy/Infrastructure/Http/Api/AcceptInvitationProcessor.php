<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\AcceptInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Dto\InvitationTokenInput;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\InvitedTenant;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * POST /v1/me/accept-invitation: makes the principal a member of the tenant of the invitation and answers the tenant.
 *
 * @implements ProcessorInterface<InvitationTokenInput, AcceptedInvitationResource>
 */
final readonly class AcceptInvitationProcessor implements ProcessorInterface
{
    public function __construct(
        private InvitedTenant $tenant,
        private CommandBus $commands,
        private CurrentPrincipal $principal,
    ) {}

    public function process(#[SensitiveParameter] mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AcceptedInvitationResource
    {
        $principal = $this->principal->get();
        $hash = InvitationToken::presented($data->token)->hash();

        return new AcceptedInvitationResource((string) $this->tenant->run($principal, $hash, function (Ulid $tenantId) use ($principal, $hash): Ulid {
            $this->commands->dispatch(new AcceptInvitationCommand($principal, $tenantId, $hash));

            return $tenantId;
        }));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommand;
use GardenManager\Identity\Tenancy\Application\Dto\TransferOwnershipInput;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/tenants/{tenantId}/transfer-ownership: makes a member an owner of the tenant of the URL in place of an owner.
 *
 * @implements ProcessorInterface<TransferOwnershipInput, null>
 */
final readonly class TransferOwnershipProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new TransferOwnershipCommand($this->principal->get(), $this->tenant->tenantId(), Uuid::fromString($data->fromUserId), Uuid::fromString($data->toUserId)));

        return null;
    }
}

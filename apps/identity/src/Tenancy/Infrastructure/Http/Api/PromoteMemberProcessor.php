<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommand;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * PUT /v1/tenants/{tenantId}/owners/{userId}: makes the member an owner of the tenant of the URL.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class PromoteMemberProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new PromoteMemberCommand($this->principal->get(), $this->tenant->tenantId(), UserVariable::of($uriVariables)));

        return null;
    }
}

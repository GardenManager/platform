<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\DeleteRoleCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * DELETE /v1/tenants/{tenantId}/roles/{id}: deletes a role of the tenant of the URL, one that is assigned to
 * someone only with confirm=true.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class DeleteRoleProcessor implements ProcessorInterface
{
    public const string CONFIRMED = 'true';

    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new DeleteRoleCommand(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'id'),
            self::CONFIRMED === $operation->getParameters()?->get('confirm', QueryParameter::class)?->getValue(),
        ));

        return null;
    }
}

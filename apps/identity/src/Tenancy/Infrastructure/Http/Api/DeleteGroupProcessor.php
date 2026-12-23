<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * DELETE /v1/tenants/{tenantId}/groups/{id}: deletes a group of the tenant of the URL, one that has members
 * or holds a role only with confirm=true.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class DeleteGroupProcessor implements ProcessorInterface
{
    public const string CONFIRMED = 'true';

    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->commands->dispatch(new DeleteGroupCommand(
            $this->principal->get(),
            $this->tenant->tenantId(),
            UriVariables::ulid($uriVariables, 'id'),
            self::CONFIRMED === $operation->getParameters()?->get('confirm', QueryParameter::class)?->getValue(),
        ));

        return null;
    }
}

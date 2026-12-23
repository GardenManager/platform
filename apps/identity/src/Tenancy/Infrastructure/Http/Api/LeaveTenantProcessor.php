<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Command\LeaveTenantCommand;
use GardenManager\Platform\Api\Http\UriVariables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;

/**
 * DELETE /v1/me/tenants/{id}: ends the membership of the principal in the tenant. The route is tenant-less and has
 * no request transaction, because row-level security shows the rows of a tenant only to a transaction that began inside
 * it.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class LeaveTenantProcessor implements ProcessorInterface
{
    public function __construct(
        private CommandBus $commands,
        private CurrentPrincipal $principal,
        private TenantContext $context,
        private TenantTransaction $transaction,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $command = new LeaveTenantCommand($this->principal->get(), UriVariables::ulid($uriVariables, 'id'));
        $this->context->reset();
        $this->context->enter($command->tenantId);
        $this->transaction->run(function () use ($command): void {
            $this->commands->dispatch($command);
        });

        return null;
    }
}

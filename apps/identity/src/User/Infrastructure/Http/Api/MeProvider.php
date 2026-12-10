<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * GET /v1/me: the user record of the principal, a 404 problem before its first POST /v1/me/session.
 *
 * @implements ProviderInterface<MeResource>
 */
final readonly class MeProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MeResource
    {
        return MeResource::fromView($this->queries->ask(new GetCurrentUserQuery($this->principal->get())));
    }
}

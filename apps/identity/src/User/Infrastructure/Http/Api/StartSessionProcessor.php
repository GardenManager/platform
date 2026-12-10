<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\User\Application\Command\ProvisionUserCommand;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Security\AccessToken\ApiUser;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * POST /v1/me/session, the login hook: provisions the user record from the claims of the access token and answers it.
 * The display name is "name", else "preferred_username"; without either, and without "email", the record has null.
 *
 * @implements ProcessorInterface<null, MeResource>
 */
final readonly class StartSessionProcessor implements ProcessorInterface
{
    private const array DISPLAY_NAME_CLAIMS = ['name', 'preferred_username'];

    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private Security $security,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MeResource
    {
        $principal = $this->principal->get();
        $user = $this->security->getUser();
        if (!$user instanceof ApiUser) {
            throw new LogicException(sprintf('The user of an access token is a %s, not a %s.', get_debug_type($user), ApiUser::class));
        }
        $displayName = null;
        foreach (self::DISPLAY_NAME_CLAIMS as $claim) {
            $displayName ??= $user->stringClaim($claim);
        }

        $this->commands->dispatch(new ProvisionUserCommand($principal, $displayName, $user->stringClaim('email')));

        return MeResource::fromView($this->queries->ask(new GetCurrentUserQuery($principal)));
    }
}

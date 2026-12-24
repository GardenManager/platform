<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\User\Application\Command\ProvisionUserCommand;
use GardenManager\Identity\User\Application\Command\RecordLoginCommand;
use GardenManager\Identity\User\Application\Dto\UserSignedIn;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Security\AccessToken\ApiService;
use GardenManager\Platform\Security\AccessToken\ApiUser;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * POST /v1/me/session, the login hook, and PUT, the renewal after a refresh of the tokens: provisions the user record from
 * the claims of the access token and answers it, after it told the other modules with UserSignedIn. Only the login hook
 * records a login, in the transaction of the record.
 * The display name is "name", else "preferred_username", cut to the length of its column; without either it is null,
 * as is an email that is missing or longer than an address can be.
 *
 * @implements ProcessorInterface<null, MeResource>
 */
final readonly class SessionProcessor implements ProcessorInterface
{
    private const array DISPLAY_NAME_CLAIMS = ['name', 'preferred_username'];
    private const int DISPLAY_NAME_LENGTH = 255;
    private const int EMAIL_LENGTH = 320;

    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private Security $security,
        private EventDispatcherInterface $dispatcher,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MeResource
    {
        $principal = $this->principal->get();
        $user = $this->security->getUser();
        if ($user instanceof ApiService) {
            throw NotAUser::principal($principal);
        }
        if (!$user instanceof ApiUser) {
            throw new LogicException(sprintf('The user of an access token is a %s, not a %s.', get_debug_type($user), ApiUser::class));
        }
        $displayName = null;
        foreach (self::DISPLAY_NAME_CLAIMS as $claim) {
            $displayName ??= $user->stringClaim($claim);
        }
        $email = $user->stringClaim('email');

        $this->commands->dispatch(new ProvisionUserCommand(
            $principal,
            null === $displayName ? null : mb_substr($displayName, 0, self::DISPLAY_NAME_LENGTH),
            null !== $email && mb_strlen($email) <= self::EMAIL_LENGTH ? $email : null,
        ));
        if ($operation instanceof Post) {
            $this->commands->dispatch(new RecordLoginCommand($principal));
        }
        $this->dispatcher->dispatch(new UserSignedIn($principal));

        return MeResource::fromView($this->queries->ask(new GetCurrentUserQuery($principal)));
    }
}

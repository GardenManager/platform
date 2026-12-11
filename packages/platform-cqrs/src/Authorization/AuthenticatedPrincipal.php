<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use LogicException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The user the security token of the request names. Its user identifier is the principal id, as the users of
 * platform-security's ApiUserProvider have it.
 */
final readonly class AuthenticatedPrincipal implements CurrentPrincipal
{
    public function __construct(
        private TokenStorageInterface $tokens,
    ) {}

    public function get(): Principal
    {
        $identifier = $this->tokens->getToken()?->getUserIdentifier() ?? '';
        if ('' === $identifier) {
            throw new Unauthenticated('The request is not authenticated.');
        }
        if (!Uuid::isValid($identifier, Uuid::FORMAT_RFC_4122)) {
            throw new LogicException(sprintf('The user identifier "%s" is not a principal id.', $identifier));
        }

        return Principal::user(Uuid::fromString($identifier));
    }
}

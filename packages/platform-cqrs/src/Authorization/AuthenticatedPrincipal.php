<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use LogicException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The user or service the security token of the request names. Its user identifier is the principal id of a user or
 * service:<name>, as ApiUser and ApiService of platform-security have it.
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

        return Principal::ofUserIdentifier($identifier)
            ?? throw new LogicException(sprintf('The user identifier "%s" is neither a principal id nor a service.', $identifier));
    }
}

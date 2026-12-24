<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\AccessToken;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The service that an access token of its own client authenticates at a service API. It is no user: it has neither a
 * principal id nor claims about a person.
 */
final readonly class ApiService implements UserInterface
{
    private const string PREFIX = 'service:';

    /**
     * @param non-empty-string $name such as identity
     */
    public function __construct(
        public string $name,
    ) {}

    public function getRoles(): array
    {
        return ['ROLE_SERVICE'];
    }

    /**
     * service:<name>, the principal of the service, which no principal id of a user equals.
     */
    public function getUserIdentifier(): string
    {
        return self::PREFIX . $this->name;
    }
}

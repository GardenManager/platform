<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Dto;

use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * The event that the login hook dispatches once it stored the user record, in the transaction of the request, outside
 * every tenant. A listener that throws fails the login.
 */
final readonly class UserSignedIn
{
    public function __construct(
        public Principal $principal,
    ) {}
}

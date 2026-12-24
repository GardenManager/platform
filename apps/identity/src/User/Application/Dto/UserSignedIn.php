<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Dto;

use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * The event that the login hook and the renewal after a refresh of the tokens dispatch once they stored the user record, in
 * the transaction of the request, outside every tenant. A listener that throws fails the login.
 */
final readonly class UserSignedIn
{
    public function __construct(
        public Principal $principal,
    ) {}
}

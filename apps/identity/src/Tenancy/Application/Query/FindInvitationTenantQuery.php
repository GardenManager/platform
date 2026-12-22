<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant of the invitation that the token with the hash may accept, asked from outside every tenant.
 *
 * @implements Query<Ulid>
 */
#[NoPermissionRequired(reason: 'The token of an invitation admits whoever presents it, and nobody else knows its hash.')]
final readonly class FindInvitationTenantQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public string $tokenHash,
    ) {}
}

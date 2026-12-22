<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

use SensitiveParameter;

/**
 * The token of an invitation link, in the body of a request so that no URL holds it.
 */
final readonly class InvitationTokenInput
{
    public function __construct(
        #[SensitiveParameter]
        public string $token = '',
    ) {}
}

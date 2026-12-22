<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The token of an invitation link, in the body of a request so that no URL holds it.
 */
final readonly class InvitationTokenInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[SensitiveParameter]
        public string $token = '',
    ) {}
}

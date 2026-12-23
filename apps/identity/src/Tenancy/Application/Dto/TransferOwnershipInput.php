<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class TransferOwnershipInput
{
    public function __construct(
        #[Assert\Sequentially([new Assert\NotBlank(), new Assert\Uuid()])]
        public string $fromUserId = '',
        #[Assert\Sequentially([new Assert\NotBlank(), new Assert\Uuid()])]
        public string $toUserId = '',
    ) {}
}

<?php

declare(strict_types=1);

namespace Fixture\Platform\Leaky\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
final class Plant
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        private string $name,
    ) {}
}

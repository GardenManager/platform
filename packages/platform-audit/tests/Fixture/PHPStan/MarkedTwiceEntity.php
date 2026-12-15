<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;

#[ORM\Entity]
#[Audit\Audited('garden.contact')]
final class MarkedTwiceEntity
{
    public function __construct(
        #[Audit\Exclude]
        #[Audit\Mask]
        private string $code,
        private ?string $email,
    ) {}
}

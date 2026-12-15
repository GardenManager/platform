<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;

#[ORM\Entity]
#[Audit\Audited('garden.plot')]
final class AuditedPlot
{
    #[Audit\Mask]
    private string $contactEmail = '';

    public function __construct(
        #[Audit\Exclude]
        private string $lockCode,
        private string $name,
    ) {}
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;

#[ORM\Entity]
#[Audit\Audited('garden.both')]
#[Audit\NotAudited(reason: 'Both at once.')]
final class BothMarksEntity {}

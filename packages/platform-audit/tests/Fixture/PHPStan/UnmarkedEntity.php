<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
final class UnmarkedEntity {}

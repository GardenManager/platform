<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

enum BedStatus: string
{
    case Fallow = 'fallow';
    case Planted = 'planted';
}

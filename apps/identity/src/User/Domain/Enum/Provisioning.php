<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Enum;

/**
 * What provisioning the record of a principal changed.
 */
enum Provisioning: string
{
    case Created = 'created';
    case Refreshed = 'refreshed';
    case Unchanged = 'unchanged';
}

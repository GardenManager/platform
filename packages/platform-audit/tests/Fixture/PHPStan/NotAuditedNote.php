<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\PHPStan;

use Doctrine\ORM\Mapping\Entity;
use GardenManager\Platform\Audit\Attribute\NotAudited;

#[Entity]
#[NotAudited(reason: self::REASON)]
final class NotAuditedNote
{
    private const string REASON = 'A note belongs to no tenant.';
}

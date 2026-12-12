<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: Probe::TABLE)]
final readonly class Probe
{
    public const string TABLE = 'persistence_probe';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING)]
        public string $id,
        #[ORM\Column(type: Types::STRING)]
        public string $note,
    ) {}
}

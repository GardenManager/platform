<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity]
final class Plant
{
    /** @var Collection<int, Plant> */
    private Collection $cuttings;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING)]
        private string $name,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $plantedAt,
    ) {
        $this->cuttings = new ArrayCollection();
    }
}

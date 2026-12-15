<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity]
#[Audit\Audited('demo.plant')]
final class Plant
{
    /** @var Collection<int, Plant> */
    private Collection $cuttings;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING)]
        #[Audit\Mask]
        private string $name,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $plantedAt,
    ) {
        $this->cuttings = new ArrayCollection();
    }
}

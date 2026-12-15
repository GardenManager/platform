<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * Audited with an owning many-to-many association that is not excluded, which the audit cannot record.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_tagged_plot')]
#[Audit\Audited('garden.plot')]
final class TaggedPlot
{
    /** @var Collection<int, Garden> */
    #[ORM\ManyToMany(targetEntity: Garden::class)]
    #[ORM\JoinTable(name: 'audit_tagged_plot_garden')]
    public Collection $gardens;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $id,
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
    ) {
        $this->gardens = new ArrayCollection();
    }
}

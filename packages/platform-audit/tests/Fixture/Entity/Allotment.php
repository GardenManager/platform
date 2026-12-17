<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;

/**
 * The root of a tenant, keyed by the tenant alone, as the tenant of identity is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_allotment')]
#[Audit\NotAudited(reason: 'The allotment of the fixture trays and seedlings only roots their tenant.')]
final class Allotment
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        public Ulid $tenantId,
    ) {}
}

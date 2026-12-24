<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A user who administers an organization and, through it, every tenant of the organization. It is not tenant data.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organization_admin')]
#[Audit\NotAudited(reason: 'The audit log of the cell records it as the grant and the revocation of the admin relation of its organization.')]
#[ORM\UniqueConstraint(name: 'organization_admin_organization_user', columns: ['organization_id', 'user_id'])]
#[ORM\Index(name: 'organization_admin_user', columns: ['user_id'])]
final class OrganizationAdmin
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Organization $organization,
        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * The user who created the organization, or whose personal organization it is.
     */
    public static function first(Organization $organization, Ulid $id, Uuid $userId, DateTimeImmutable $now): self
    {
        return new self($id, $organization, $userId, $now);
    }

    /**
     * A user whom an admin of the organization made an admin too.
     */
    public static function granted(Organization $organization, Ulid $id, Uuid $userId, DateTimeImmutable $now): self
    {
        return new self($id, $organization, $userId, $now);
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function organizationId(): Ulid
    {
        return $this->organization->id();
    }

    /**
     * The principal id of the user.
     */
    public function userId(): Uuid
    {
        return $this->userId;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}

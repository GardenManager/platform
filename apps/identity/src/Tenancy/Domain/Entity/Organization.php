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
 * A customer, which owns one tenant or several. It is not tenant data. A personal organization is the one that self
 * sign-up creates for a principal, who has at most one.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organization')]
#[Audit\NotAudited(reason: 'An organization belongs to no tenant, and the audit log holds the entries of a tenant only.')]
#[ORM\UniqueConstraint(name: 'organization_personal_principal_id', columns: ['personal_principal_id'])]
final class Organization
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $id,
        #[ORM\Column(type: Types::STRING, length: 255)]
        private string $name,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(type: 'uuid', nullable: true)]
        private ?Uuid $personalPrincipalId,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    public static function create(Ulid $id, string $name, DateTimeImmutable $now): self
    {
        return new self($id, $name, $now, null);
    }

    /**
     * The personal organization of the principal, which self sign-up creates.
     */
    public static function personal(Ulid $id, Uuid $principalId, string $name, DateTimeImmutable $now): self
    {
        return new self($id, $name, $now, $principalId);
    }

    public function id(): Ulid
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * The principal whose personal organization this is; null for any other organization.
     */
    public function personalPrincipalId(): ?Uuid
    {
        return $this->personalPrincipalId;
    }
}

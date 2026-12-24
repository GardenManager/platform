<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Uuid;

/**
 * The record of a user, keyed by the principal id, with the display name and email the provider last asserted.
 * It is not tenant data. The provider owns the profile; this is a cached copy.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[Audit\Audited('identity.user', cell: true)]
final class User
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        private Uuid $principalId,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        #[Audit\Mask]
        private ?string $displayName,
        #[ORM\Column(type: Types::STRING, length: 320, nullable: true)]
        #[Audit\Mask]
        private ?string $email,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $updatedAt,
    ) {}

    public function principalId(): Uuid
    {
        return $this->principalId;
    }

    public function displayName(): ?string
    {
        return $this->displayName;
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function hasProfile(?string $displayName, ?string $email): bool
    {
        return $this->displayName === $displayName && $this->email === $email;
    }

    public function changeProfile(?string $displayName, ?string $email, DateTimeImmutable $now): void
    {
        $this->displayName = $displayName;
        $this->email = $email;
        $this->updatedAt = $now;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * When the display name or the email last changed, or the record was created.
     */
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class InvitationView
{
    /** The status of a pending invitation past its expiry, which no row holds. */
    public const string EXPIRED = 'expired';

    /**
     * @param string|null $email null once the invitation is closed
     */
    public function __construct(
        public Ulid $id,
        public Ulid $tenantId,
        public ?string $email,
        public string $status,
        public Uuid $inviterId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public int $version,
    ) {}

    public static function of(Invitation $invitation, DateTimeImmutable $now): self
    {
        $expired = InvitationStatus::Pending === $invitation->status() && $invitation->expiresAt() <= $now;

        return new self($invitation->id(), $invitation->tenantId(), $invitation->email(), $expired ? self::EXPIRED : $invitation->status()->value, $invitation->inviterId(), $invitation->createdAt(), $invitation->expiresAt(), $invitation->version());
    }
}

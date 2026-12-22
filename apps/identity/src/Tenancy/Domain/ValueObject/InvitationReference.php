<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use Symfony\Component\Uid\Ulid;

/**
 * What the token of an invitation tells about it outside its tenant, without the address.
 */
final readonly class InvitationReference
{
    public function __construct(
        public Ulid $tenantId,
        public Ulid $invitationId,
        public InvitationStatus $status,
        public DateTimeImmutable $expiresAt,
    ) {}
}

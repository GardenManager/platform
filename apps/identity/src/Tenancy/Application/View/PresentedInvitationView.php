<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use DateTimeImmutable;
use Symfony\Component\Uid\Ulid;

/**
 * An invitation as whoever presents its token sees it, without the address it was sent to.
 */
final readonly class PresentedInvitationView
{
    public function __construct(
        public Ulid $invitationId,
        public Ulid $tenantId,
        public string $tenantName,
        public ?string $inviterName,
        public DateTimeImmutable $expiresAt,
        public bool $member,
    ) {}
}

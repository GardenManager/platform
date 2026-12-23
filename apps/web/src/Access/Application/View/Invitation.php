<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

use DateTimeImmutable;
use Symfony\Component\Uid\Ulid;

/**
 * An invitation to a tenant with the user who created it.
 */
final readonly class Invitation
{
    /** The invitations that are pending or expired. */
    public const string OPEN = 'open';
    /** The invitations that were accepted or revoked. */
    public const string CLOSED = 'closed';

    /**
     * @param string|null $email  the invited address, null once the invitation is closed
     * @param string      $status pending, expired, accepted or revoked
     */
    public function __construct(
        public Ulid $id,
        public ?string $email,
        public string $status,
        public Member $inviter,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
    ) {}

    public function isOpen(): bool
    {
        return in_array($this->status, ['pending', 'expired'], true);
    }
}

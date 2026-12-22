<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * An invitation as the user who presents its token sees it; the tenant is known only while the invitation is open.
 */
final readonly class PresentedInvitation
{
    private function __construct(
        public InvitationState $state,
        public ?Ulid $tenantId,
        public string $tenantName,
        public ?string $inviterName,
    ) {}

    public static function open(Ulid $tenantId, string $tenantName, ?string $inviterName, bool $member): self
    {
        return new self($member ? InvitationState::Member : InvitationState::Open, $tenantId, $tenantName, $inviterName);
    }

    public static function closed(InvitationState $state): self
    {
        return new self($state, null, '', null);
    }
}

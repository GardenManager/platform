<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the token of an invitation is good for, for the signed-in user.
 */
enum InvitationState
{
    /** The user may accept it. */
    case Open;
    /** The user is a member of the tenant already; someone else may accept it. */
    case Member;
    case Expired;
    case Used;
    case Revoked;
    /** No invitation has the token, or a newer link replaced it. */
    case Unknown;
    /** The tenant is not active. */
    case Unavailable;

    /**
     * The state that the type of a problem of identity tells, or null for any other problem.
     */
    public static function ofProblem(string $type): ?self
    {
        return match ($type) {
            'already-member' => self::Member,
            'invitation-expired' => self::Expired,
            'invitation-already-accepted' => self::Used,
            'invitation-revoked' => self::Revoked,
            'invitation-not-found' => self::Unknown,
            'tenant-provisioning', 'tenant-provisioning-failed', 'tenant-suspended', 'tenant-deleting', 'tenant-not-found' => self::Unavailable,
            default => null,
        };
    }

    /**
     * The status of the page that shows the state.
     */
    public function status(): int
    {
        return match ($this) {
            self::Open, self::Member => 200,
            self::Expired, self::Used, self::Revoked => 410,
            self::Unknown => 404,
            self::Unavailable => 409,
        };
    }

    public function title(string $tenantName): TranslatableMessage
    {
        return match ($this) {
            self::Open => new TranslatableMessage('invitation.open.title', ['tenant' => $tenantName], 'tenancy'),
            self::Member => new TranslatableMessage('invitation.member.title', ['tenant' => $tenantName], 'tenancy'),
            self::Expired => new TranslatableMessage('invitation.expired.title', domain: 'tenancy'),
            self::Used => new TranslatableMessage('invitation.used.title', domain: 'tenancy'),
            self::Revoked => new TranslatableMessage('invitation.revoked.title', domain: 'tenancy'),
            self::Unknown => new TranslatableMessage('invitation.unknown.title', domain: 'tenancy'),
            self::Unavailable => new TranslatableMessage('invitation.unavailable.title', domain: 'tenancy'),
        };
    }

    public function message(?string $inviterName): TranslatableMessage
    {
        return match ($this) {
            self::Open => null === $inviterName
                ? new TranslatableMessage('invitation.open.message', domain: 'tenancy')
                : new TranslatableMessage('invitation.open.message_from', ['inviter' => $inviterName], 'tenancy'),
            self::Member => new TranslatableMessage('invitation.member.message', domain: 'tenancy'),
            self::Expired => new TranslatableMessage('invitation.expired.message', domain: 'tenancy'),
            self::Used => new TranslatableMessage('invitation.used.message', domain: 'tenancy'),
            self::Revoked => new TranslatableMessage('invitation.revoked.message', domain: 'tenancy'),
            self::Unknown => new TranslatableMessage('invitation.unknown.message', domain: 'tenancy'),
            self::Unavailable => new TranslatableMessage('invitation.unavailable.message', domain: 'tenancy'),
        };
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Application\Command;

use DateTimeImmutable;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * Sends the invitation to a tenant to the invited address.
 */
#[NoPermissionRequired(reason: 'The notification consumer sends what another service asked for; the command that invited checked its permission.')]
final readonly class SendInvitationEmailCommand implements Command
{
    /**
     * @param Ulid        $emailId     the id of the event that asks for the email, the same at every attempt
     * @param string      $link        the invitation link, a secret
     * @param string|null $inviterName null when the user who invites has no name
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $emailId,
        #[SensitiveParameter]
        public string $recipient,
        #[SensitiveParameter]
        public string $link,
        public string $tenantName,
        public ?string $inviterName,
        public DateTimeImmutable $expiresAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\InvitationEmails;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Secret\SecretSealer;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * Asks notification for the invitation email through the outbox of identity, with the link sealed for notification.
 */
final readonly class OutboxInvitationEmails implements InvitationEmails
{
    public const string SEND = 'notification.invitation-email.send.v1';
    public const string PATH = '/invitation';

    private const int MAX_NAME_LENGTH = 255;

    /**
     * @param string $webBaseUrl the public address of web
     */
    public function __construct(
        private OutboxEmitter $outbox,
        private SecretSealer $secrets,
        private string $webBaseUrl,
    ) {}

    public function send(Invitation $invitation, InvitationToken $token, string $tenantName, ?string $senderName): void
    {
        $emailId = new Ulid();
        $sender = self::line($senderName ?? '');
        $this->outbox->emit(self::SEND, $emailId, 1, [
            'recipient' => $invitation->email() ?? throw new LogicException('A closed invitation has no address.'),
            'sealedLink' => $this->secrets->seal(self::SEND, $emailId, 'sealedLink', $this->link($token)),
            'tenantName' => self::line($tenantName) ?? (string) $invitation->tenantId(),
            ...(null === $sender ? [] : ['inviterName' => $sender]),
            'expiresAt' => $invitation->expiresAt()->format(DATE_RFC3339),
        ]);
    }

    private function link(InvitationToken $token): string
    {
        if (!str_starts_with($this->webBaseUrl, 'https://')) {
            throw new LogicException('WEB_BASE_URL is no https address.');
        }

        return rtrim($this->webBaseUrl, '/') . self::PATH . '?token=' . rawurlencode($token->reveal());
    }

    /**
     * The name as the contract takes it, without control characters, or null when nothing is left.
     */
    private static function line(string $name): ?string
    {
        $line = mb_substr(trim((string) preg_replace('/\p{Cc}+/u', ' ', $name)), 0, self::MAX_NAME_LENGTH);

        return '' === $line ? null : $line;
    }
}

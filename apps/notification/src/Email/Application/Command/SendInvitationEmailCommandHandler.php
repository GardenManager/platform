<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Application\Command;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;
use GardenManager\Notification\Email\Application\EmailSender;
use GardenManager\Notification\Email\Domain\Exception\InvitationExpired;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Translation\TranslatableMessage;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SendInvitationEmailCommandHandler
{
    public function __construct(
        private EmailSender $emails,
        private ClockInterface $clock,
    ) {}

    public function __invoke(SendInvitationEmailCommand $command): void
    {
        $now = $this->clock->now();
        if ($command->expiresAt <= $now) {
            throw new InvitationExpired($command->expiresAt);
        }
        $names = [
            'tenant' => $command->tenantName,
            'inviter' => $command->inviterName ?? '',
            'has_inviter' => null === $command->inviterName ? 'no' : 'yes',
        ];

        $this->emails->send(new OutgoingEmail(
            $command->emailId,
            $command->recipient,
            new TranslatableMessage('invitation.subject', $names, 'email'),
            'invitation',
            [
                'names' => $names,
                'link' => $command->link,
                'expires_at' => $command->expiresAt,
                'days' => $now->diff($command->expiresAt)->days,
            ],
        ));
    }
}

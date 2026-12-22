<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Messaging;

use DateTimeImmutable;
use GardenManager\Notification\Email\Application\Command\SendInvitationEmailCommand;
use GardenManager\Notification\Email\Domain\Exception\InvitationExpired;
use GardenManager\Notification\Email\Infrastructure\Mailer\EmailRefused;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;

/**
 * Sends the invitation email that a command on notification.send-email.v1 asks for, as the notification service. The
 * mail server accepts the email before the transaction that claims the event in the inbox commits, so an email is never
 * lost, and a consumer that dies between the two sends it again.
 */
#[AsEventHandler(self::TYPE)]
final readonly class InvitationEmailHandler implements EventHandler
{
    public const string TYPE = 'notification.invitation-email.send.v1';

    public function __construct(
        private CommandBus $commands,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $inviter = $event->data->inviterName ?? null;
        $command = new SendInvitationEmailCommand(
            Principal::service('notification'),
            $event->tenantId ?? throw new UnprocessableEvent('The command names no tenant.'),
            $event->id,
            self::text($event, 'recipient'),
            self::text($event, 'link'),
            self::text($event, 'tenantName'),
            is_string($inviter) ? $inviter : null,
            new DateTimeImmutable(self::text($event, 'expiresAt')),
        );
        try {
            $this->commands->dispatch($command);
        } catch (InvitationExpired|EmailRefused $exception) {
            throw new UnprocessableEvent($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * A field that the schema of the command requires.
     */
    private static function text(ConsumedEvent $event, string $field): string
    {
        $value = $event->data->{$field} ?? null;

        return is_string($value) ? $value : throw new UnprocessableEvent(sprintf('The command has no %s.', $field));
    }
}

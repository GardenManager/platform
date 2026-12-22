<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Unit\Email\Application\Command;

use DateTimeImmutable;
use GardenManager\Notification\Email\Application\Command\SendInvitationEmailCommand;
use GardenManager\Notification\Email\Application\Command\SendInvitationEmailCommandHandler;
use GardenManager\Notification\Email\Domain\Exception\InvitationExpired;
use GardenManager\Notification\Tests\Fixture\Email\RecordingEmailSender;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;

#[CoversClass(SendInvitationEmailCommandHandler::class)]
#[CoversClass(SendInvitationEmailCommand::class)]
#[CoversClass(InvitationExpired::class)]
final class SendInvitationEmailCommandHandlerTest extends TestCase
{
    private RecordingEmailSender $emails;
    private SendInvitationEmailCommandHandler $handler;

    protected function setUp(): void
    {
        $this->emails = new RecordingEmailSender();
        $this->handler = new SendInvitationEmailCommandHandler($this->emails, new MockClock('2026-12-22T12:00:00Z'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function expiries(): iterable
    {
        yield 'less than a day' => ['2026-12-23T11:59:59Z', 0];
        yield 'a day' => ['2026-12-23T12:00:00Z', 1];
        yield 'two weeks, in another offset' => ['2027-01-05T14:00:00+02:00', 14];
    }

    #[DataProvider('expiries')]
    public function testTheEmailNamesTheWholeDaysLeft(string $expiresAt, int $days): void
    {
        $command = self::command($expiresAt);

        ($this->handler)($command);

        self::assertCount(1, $this->emails->sent);
        self::assertSame($command->emailId, $this->emails->sent[0]->id);
        self::assertSame($command->recipient, $this->emails->sent[0]->recipient);
        self::assertSame($command->link, $this->emails->sent[0]->context['link'] ?? null);
        self::assertSame($days, $this->emails->sent[0]->context['days'] ?? null);
    }

    public function testAnExpiredInvitationIsNotSent(): void
    {
        try {
            ($this->handler)(self::command('2026-12-22T12:00:00Z'));
            self::fail('The email of an expired invitation was sent.');
        } catch (InvitationExpired $exception) {
            self::assertSame('The invitation expired at 2026-12-22T12:00:00+00:00, before its email was sent.', $exception->getMessage());
        }
        self::assertSame([], $this->emails->sent);
    }

    private static function command(string $expiresAt): SendInvitationEmailCommand
    {
        return new SendInvitationEmailCommand(
            Principal::service('notification'),
            new Ulid(),
            new Ulid(),
            'invitee@example.com',
            'https://app.example.com/invitations/secret-token',
            'Riverside Garden',
            null,
            new DateTimeImmutable($expiresAt),
        );
    }
}

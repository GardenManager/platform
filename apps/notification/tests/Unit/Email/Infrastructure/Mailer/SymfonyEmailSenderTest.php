<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Unit\Email\Infrastructure\Mailer;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;
use GardenManager\Notification\Email\Infrastructure\Mailer\EmailDeferred;
use GardenManager\Notification\Email\Infrastructure\Mailer\EmailRefused;
use GardenManager\Notification\Email\Infrastructure\Mailer\MailServerUnavailable;
use GardenManager\Notification\Email\Infrastructure\Mailer\SymfonyEmailSender;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Throwable;

#[CoversClass(SymfonyEmailSender::class)]
#[CoversClass(EmailRefused::class)]
#[CoversClass(EmailDeferred::class)]
#[CoversClass(MailServerUnavailable::class)]
#[CoversClass(OutgoingEmail::class)]
final class SymfonyEmailSenderTest extends TestCase
{
    private const string LINK = 'https://app.example.com/invitations/secret-token';
    private const string RECIPIENT = 'invitee@example.com';

    /**
     * @return iterable<string, array{Throwable, class-string<Throwable>, string}>
     */
    public static function failures(): iterable
    {
        $reply = static fn(string $response, int $code): UnexpectedResponseException => new UnexpectedResponseException(
            sprintf('Expected response code "250" but got code "%d", with message "%s".', $code, $response),
            $code,
        );
        yield 'a refused recipient' => [$reply('550 5.1.1 <' . self::RECIPIENT . '>: no such user', 550), EmailRefused::class, 'The mail server refused the email with 550 5.1.1.'];
        yield 'refused content' => [$reply('554 Blocked, it contains ' . self::LINK, 554), EmailRefused::class, 'The mail server refused the email with 554.'];
        yield 'a deferred recipient' => [$reply('451 4.7.1 ' . self::RECIPIENT . ' is greylisted', 451), EmailDeferred::class, 'The mail server deferred the email with 451 4.7.1.'];
        yield 'a server that closes the connection' => [$reply('421 4.3.2 Shutting down', 421), MailServerUnavailable::class, 'The mail server is unavailable: it answered with 421 4.3.2.'];
        yield 'an empty reply' => [new UnexpectedResponseException('Expected response code "250" but got empty code.', 0), MailServerUnavailable::class, 'The mail server is unavailable: it answered with an empty reply.'];
        yield 'an unreachable server' => [new TransportException('Connection could not be established with host "mailpit:1025"'), MailServerUnavailable::class, 'The mail server is unavailable: Connection could not be established with host "mailpit:1025"'];
    }

    /**
     * @param class-string<Throwable> $class
     */
    #[DataProvider('failures')]
    public function testAFailureTellsWhetherToTryAgainAndQuotesNoReply(Throwable $failure, string $class, string $message): void
    {
        $mailer = self::createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException($failure);

        try {
            self::sender($mailer)->send(self::email(self::RECIPIENT));
            self::fail('The email was sent.');
        } catch (EmailRefused|EmailDeferred|MailServerUnavailable $exception) {
            self::assertInstanceOf($class, $exception);
            self::assertSame($message, $exception->getMessage());
            self::assertSame(MailServerUnavailable::class === $class, $exception instanceof TransientFailure);
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('secret-token', (string) $exception);
            self::assertStringNotContainsString(self::RECIPIENT, (string) $exception);
        }
    }

    public function testAnInvalidAddressIsRefusedWithoutNamingIt(): void
    {
        $this->expectException(EmailRefused::class);
        $this->expectExceptionMessageIsOrContains('The recipient is no valid email address.');

        self::sender(self::createStub(MailerInterface::class))->send(self::email('no address'));
    }

    public function testTheMessageIdComesFromTheEmailSoThatASecondSendingIsTheSameMessage(): void
    {
        $sent = [];
        $mailer = self::createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (TemplatedEmail $email) use (&$sent): void {
            $sent[] = $email;
        });
        $email = self::email(self::RECIPIENT);

        self::sender($mailer)->send($email);
        self::sender($mailer)->send($email);

        self::assertCount(2, $sent);
        foreach ($sent as $message) {
            self::assertSame('<' . strtolower((string) $email->id) . '@gm.example.com>', $message->getHeaders()->get('Message-ID')?->getBodyAsString());
            self::assertSame('auto-generated', $message->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
            self::assertSame(['"Garden Manager" <no-reply@gm.example.com>'], array_map(static fn(Address $from): string => $from->toString(), $message->getFrom()));
        }
    }

    private static function sender(MailerInterface $mailer): SymfonyEmailSender
    {
        return new SymfonyEmailSender($mailer, new IdentityTranslator(), new NullLogger(), 'Garden Manager <no-reply@gm.example.com>');
    }

    private static function email(string $recipient): OutgoingEmail
    {
        return new OutgoingEmail(new Ulid(), $recipient, new TranslatableMessage('invitation.subject', domain: 'email'), 'invitation', ['link' => self::LINK]);
    }
}

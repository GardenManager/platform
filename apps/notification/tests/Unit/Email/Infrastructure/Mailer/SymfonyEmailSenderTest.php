<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Unit\Email\Infrastructure\Mailer;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;
use GardenManager\Notification\Email\Infrastructure\Mailer\EmailDeferred;
use GardenManager\Notification\Email\Infrastructure\Mailer\EmailRefused;
use GardenManager\Notification\Email\Infrastructure\Mailer\MailServerUnavailable;
use GardenManager\Notification\Email\Infrastructure\Mailer\SymfonyEmailSender;
use GardenManager\Notification\Tests\Fixture\Mailer\ScriptedMailServer;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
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
        $reply = static function (string $response, int $code): UnexpectedResponseException {
            $exception = new UnexpectedResponseException(sprintf('Expected response code "250" but got code "%d", with message "%s".', $code, $response), $code);
            $exception->appendDebug('[2026-12-22T12:00:00.000000Z] > RCPT TO:<' . self::RECIPIENT . ">\n");

            return $exception;
        };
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

    /**
     * @return iterable<string, array{list<string>, class-string<Throwable>, string}>
     */
    public static function conversations(): iterable
    {
        $unavailable = 'The mail server is unavailable: ';
        $hello = ['220 ready', '250 mail.example.com'];
        yield 'a greeting that turns every client away' => [['554 No service'], MailServerUnavailable::class, $unavailable . 'it answered with 554.'];
        yield 'a greeting of a busy server' => [['450 Try later'], MailServerUnavailable::class, $unavailable . 'it answered with 450.'];
        yield 'a refused hello' => [['220 ready', '550 No', '550 No'], MailServerUnavailable::class, $unavailable . 'it answered with 550.'];
        yield 'no TLS at the moment' => [['220 ready', "250-mail.example.com\r\n250 STARTTLS", '454 4.7.0 TLS not available'], MailServerUnavailable::class, $unavailable . 'it answered with 454 4.7.0.'];
        yield 'a refused sign-in' => [['220 ready', "250-mail.example.com\r\n250 AUTH LOGIN", '535 5.7.8 Wrong password of cell-user', '250 reset'], MailServerUnavailable::class, $unavailable . 'it answered with 535 5.7.8.'];
        yield 'no sign-in the mailer knows' => [['220 ready', "250-mail.example.com\r\n250 AUTH GSSAPI"], MailServerUnavailable::class, $unavailable . 'Failed to find an authenticator supported by the SMTP server, which currently supports: "gssapi".'];
        yield 'a sender without a sign-in' => [[...$hello, '530 5.7.0 Sign in first'], MailServerUnavailable::class, $unavailable . 'it answered with 530 5.7.0.'];
        yield 'a server without space' => [[...$hello, '452 4.3.1 Out of space'], MailServerUnavailable::class, $unavailable . 'it answered with 452 4.3.1.'];
        yield 'a refused recipient' => [[...$hello, '250 sender', '550 5.1.1 Unknown', '250 reset'], EmailRefused::class, 'The mail server refused the email with 550 5.1.1.'];
        yield 'a deferred recipient' => [[...$hello, '250 sender', '451 4.7.1 Greylisted', '250 reset'], EmailDeferred::class, 'The mail server deferred the email with 451 4.7.1.'];
        yield 'a server that closes at the recipient' => [[...$hello, '250 sender', '421 4.3.2 Shutting down'], MailServerUnavailable::class, $unavailable . 'it answered with 421 4.3.2.'];
        yield 'refused content' => [[...$hello, '250 sender', '250 recipient', '354 go', '554 5.7.1 Spam', '250 reset'], EmailRefused::class, 'The mail server refused the email with 554 5.7.1.'];
        yield 'a connection lost before the acceptance' => [[...$hello, '250 sender', '250 recipient', '354 go'], MailServerUnavailable::class, $unavailable . 'it answered with an empty reply.'];
    }

    /**
     * @param list<string>            $replies
     * @param class-string<Throwable> $class
     */
    #[DataProvider('conversations')]
    public function testOnlyAReplyToTheRecipientOrTheContentIsAboutTheEmail(array $replies, string $class, string $message): void
    {
        $server = new ScriptedMailServer($replies);
        $transport = new EsmtpTransport('127.0.0.1', $server->port, false);
        $transport->setUsername('cell-user');
        $transport->setPassword('cell-password');
        $mailer = self::createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (TemplatedEmail $email) use ($transport): void {
            $transport->send($email->text(self::LINK));
        });

        try {
            self::sender($mailer)->send(self::email(self::RECIPIENT));
            self::fail('The email was sent.');
        } catch (EmailRefused|EmailDeferred|MailServerUnavailable $exception) {
            self::assertInstanceOf($class, $exception);
            self::assertSame($message, $exception->getMessage());
        } finally {
            $transport->stop();
            $server->stop();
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

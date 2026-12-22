<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Integration\Email;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use GardenManager\Notification\Email\Application\Command\SendInvitationEmailCommandHandler;
use GardenManager\Notification\Email\Infrastructure\Mailer\MailServerUnavailable;
use GardenManager\Notification\Email\Infrastructure\Mailer\SymfonyEmailSender;
use GardenManager\Notification\Email\Infrastructure\Messaging\InvitationEmailHandler;
use GardenManager\Notification\Tests\Fixture\Consumer\RecordedTopic;
use GardenManager\Notification\Tests\Fixture\Email\InvitationCommands;
use GardenManager\Notification\Tests\Fixture\Mailer\RecordingTransport;
use GardenManager\Platform\Messaging\Consumer\Consumer;
use GardenManager\Platform\Messaging\Consumer\ConsumerMetrics;
use GardenManager\Platform\Messaging\Consumer\ConsumerOptions;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use GardenManager\Platform\Messaging\Consumer\InboxRetentionRepository;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Uid\Ulid;

/**
 * Invitation commands through the consumer of the service, from the record to the mail server, on the test database.
 */
#[CoversClass(InvitationEmailHandler::class)]
#[CoversClass(SendInvitationEmailCommandHandler::class)]
#[CoversClass(SymfonyEmailSender::class)]
#[CoversClass(MailServerUnavailable::class)]
final class InvitationEmailTest extends KernelTestCase
{
    private string $token;
    private RecordedSpans $spans;
    private RecordedLogs $logs;

    protected function setUp(): void
    {
        $this->token = 'secret-' . bin2hex(random_bytes(16));
        RecordingTransport::clear();
        $this->spans = RecordedSpans::start();
        $this->logs = RecordedLogs::start();
        self::bootKernel();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->logs->stop();
        $this->spans->stop();
        parent::tearDown();
    }

    public function testACommandSendsOneEmailWithTheInvitationLink(): void
    {
        $command = InvitationCommands::command($this->token);

        $topic = $this->consume([InvitationCommands::record($command)]);

        self::assertSame([0], $topic->committed);
        self::assertSame([], $topic->deadLetters);
        $emails = RecordingTransport::accepted();
        self::assertCount(1, $emails);
        self::assertSame([InvitationCommands::RECIPIENT], array_map(static fn($address): string => $address->getAddress(), $emails[0]->getTo()));
        self::assertSame('Alex Gardener invited you to Riverside Garden', $emails[0]->getSubject());
        $html = (string) $emails[0]->getHtmlBody();
        $text = (string) $emails[0]->getTextBody();
        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('<a href="' . htmlspecialchars(InvitationCommands::link($this->token)) . '"', $html);
        self::assertStringContainsString("\n" . InvitationCommands::link($this->token) . "\n", $text);
        foreach ([$html, $text] as $body) {
            self::assertStringContainsString('Alex Gardener invited you to work together in Riverside Garden on Garden Manager.', $body);
            self::assertStringContainsString('The invitation is valid for 7 more days, until ', $body);
        }
        self::assertNotContains('Translation not found.', CapturedLog::messages());
        self::assertSame([[self::ulid($command, 'id')->toRfc4122(), InvitationCommands::TYPE]], $this->inbox($command));
    }

    public function testACommandDeliveredAgainSendsNoSecondEmail(): void
    {
        $command = InvitationCommands::command($this->token);

        $topic = $this->consume([InvitationCommands::record($command), InvitationCommands::record($command, 1)]);

        self::assertSame([0, 1], $topic->committed);
        self::assertSame([], $topic->deadLetters);
        self::assertCount(1, RecordingTransport::accepted());
    }

    public function testNamesAreEscapedInHtmlAndTheInviterMayHaveNone(): void
    {
        $command = InvitationCommands::command($this->token, ['tenantName' => 'Roses & <b>Herbs</b>', 'inviterName' => null]);

        $this->consume([InvitationCommands::record($command)]);

        $email = RecordingTransport::accepted()[0] ?? self::fail('No email was sent.');
        self::assertSame('You are invited to Roses & <b>Herbs</b>', $email->getSubject());
        self::assertStringContainsString('You are invited to work together in Roses &amp; &lt;b&gt;Herbs&lt;/b&gt; on Garden Manager.', (string) $email->getHtmlBody());
        self::assertStringContainsString('You are invited to work together in Roses & <b>Herbs</b> on Garden Manager.', (string) $email->getTextBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function expiries(): iterable
    {
        yield 'hours' => ['+3 hours', 'The invitation is valid for less than a day, until '];
        yield 'one day' => ['+25 hours', 'The invitation is valid for 1 more day, until '];
    }

    #[DataProvider('expiries')]
    public function testTheValidityIsAPlural(string $expiry, string $validity): void
    {
        $expiresAt = new DateTimeImmutable($expiry);

        $this->consume([InvitationCommands::record(InvitationCommands::command($this->token, ['expiresAt' => $expiresAt->format(DATE_RFC3339)]))]);

        $text = (string) preg_replace('/\s+/u', ' ', (string) (RecordingTransport::accepted()[0] ?? null)?->getTextBody());
        self::assertStringContainsString($validity . $expiresAt->format('F j, Y, g:i A') . ' UTC.', $text);
    }

    public function testACommandThatFailsItsSchemaIsDeadLetteredAndTheNextOneIsSent(): void
    {
        $invalid = InvitationCommands::command($this->token, ['recipient' => 'no address']);
        $next = InvitationCommands::command($this->token);

        $topic = $this->consume([InvitationCommands::record($invalid), InvitationCommands::record($next, 1)]);

        self::assertSame([0, 1], $topic->committed);
        self::assertSame(['schema-invalid'], $topic->deadLetterHeaders('dlq-reason'));
        self::assertCount(1, RecordingTransport::accepted());
        $this->assertNothingLeaks($topic);
    }

    /**
     * @return iterable<string, array{Closure(string): stdClass, string}>
     */
    public static function unusableLinks(): iterable
    {
        yield 'a link in clear' => [static fn(string $token): stdClass => InvitationCommands::command($token, ['sealedLink' => InvitationCommands::link($token)]), 'schema-invalid'];
        yield 'a link sealed for another command' => [static function (string $token): stdClass {
            $command = InvitationCommands::command($token);
            $command->subject = new Ulid()->toRfc4122();

            return $command;
        }, 'unprocessable'];
        yield 'a sealed link that is no https address' => [static fn(string $token): stdClass => InvitationCommands::command($token, link: 'http://app.example.com/' . $token), 'unprocessable'];
    }

    /**
     * @param Closure(string): stdClass $command
     */
    #[DataProvider('unusableLinks')]
    public function testACommandWithoutAUsableSealedLinkIsDeadLetteredAndItsLinkStaysHidden(Closure $command, string $reason): void
    {
        $topic = $this->consume([InvitationCommands::record($command($this->token))]);

        self::assertSame([$reason], $topic->deadLetterHeaders('dlq-reason'));
        self::assertSame([], RecordingTransport::accepted());
        $this->assertNothingLeaks($topic);
    }

    public function testAnInvitationThatExpiredIsDeadLettered(): void
    {
        $topic = $this->consume([InvitationCommands::record(InvitationCommands::command($this->token, ['expiresAt' => '2026-01-01T00:00:00Z']))]);

        self::assertSame(['unprocessable'], $topic->deadLetterHeaders('dlq-reason'));
        self::assertSame([], RecordingTransport::accepted());
    }

    public function testAnUnavailableMailServerIsTriedUntilItTakesTheEmailOnce(): void
    {
        $attempts = 0;
        RecordingTransport::clear(static function () use (&$attempts): void {
            if (++$attempts <= 8) {
                throw new TransportException('Connection could not be established with host "mailpit:1025"');
            }
        });
        $command = InvitationCommands::command($this->token);

        $topic = $this->consume([InvitationCommands::record($command)]);

        self::assertSame(9, $attempts);
        self::assertSame([], $topic->deadLetters);
        self::assertSame([0], $topic->committed);
        self::assertCount(1, RecordingTransport::accepted());
        $this->assertNothingLeaks($topic);
    }

    /**
     * @return iterable<string, array{int, int, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'refused for good' => [550, 1, 'unprocessable', 'The mail server refused the email with 550 5.7.1.'];
        yield 'deferred at every attempt' => [451, 5, 'retries-exhausted', 'The mail server deferred the email with 451 5.7.1.'];
    }

    /**
     * The mail server quotes the recipient and the link in its reply.
     */
    #[DataProvider('refusals')]
    public function testARefusedEmailIsDeadLetteredAndItsLinkReachesNoLogTraceOrHeader(int $code, int $expected, string $reason, string $message): void
    {
        $attempts = 0;
        $link = InvitationCommands::link($this->token);
        RecordingTransport::clear(static function () use (&$attempts, $code, $link): void {
            ++$attempts;

            $exception = new UnexpectedResponseException(sprintf('Expected response code "250" but got code "%1$d", with message "%1$d 5.7.1 %2$s: %3$s is blocked".', $code, InvitationCommands::RECIPIENT, $link), $code);
            $exception->appendDebug('> RCPT TO:<' . InvitationCommands::RECIPIENT . ">\n");

            throw $exception;
        });
        $command = InvitationCommands::command($this->token);
        $record = InvitationCommands::record($command);

        $topic = $this->consume([$record]);

        self::assertSame($expected, $attempts);
        self::assertSame([], $this->inbox($command));
        self::assertCount(1, $topic->deadLetters);
        self::assertSame($record, $topic->deadLetters[0]['record']);
        self::assertSame([$reason], $topic->deadLetterHeaders('dlq-reason'));
        self::assertSame([$message], $topic->deadLetterHeaders('dlq-message'));
        $this->assertNothingLeaks($topic);
    }

    /**
     * Runs the consumer of the service, with its handlers and its inbox, over the records.
     *
     * @param list<Record> $records
     */
    private function consume(array $records): RecordedTopic
    {
        $topic = new RecordedTopic($records);
        $consumer = new Consumer(
            $topic,
            $this->service(EventDecoder::class),
            $this->service(EventHandlers::class),
            $this->service(EventProcessor::class),
            $topic,
            $this->service(InboxRetentionRepository::class),
            $this->service(ConsumerMetrics::class),
            new NativeClock(),
            $this->service(LoggerInterface::class),
            new ConsumerOptions('notification.emails', backoff: 1, maxBackoff: 1, pollTimeout: 1),
        );
        $topic->end = Closure::fromCallable(static function () use ($topic, $consumer, $records): void {
            if (count($topic->committed) === count($records)) {
                $consumer->stop();
            }
        });
        $consumer->run();

        return $topic;
    }

    private function assertNothingLeaks(RecordedTopic $topic): void
    {
        $observed = [
            'the log' => CapturedLog::output(),
            'the exported log records' => implode("\n", array_map(static fn($record): string => json_encode([$record->getBody(), $record->getAttributes()->toArray()], JSON_THROW_ON_ERROR), $this->logs->records())),
            'the spans' => $this->spans->dump(),
            'the dead-letter headers' => json_encode(array_column($topic->deadLetters, 'headers'), JSON_THROW_ON_ERROR),
        ];
        self::assertStringContainsString('notification.emails', $observed['the log']);
        self::assertStringContainsString(InvitationCommands::TOPIC, $observed['the spans']);
        self::assertNotSame('', $observed['the exported log records']);
        foreach ($observed as $name => $content) {
            self::assertStringNotContainsString($this->token, $content, $name);
            self::assertStringNotContainsString(InvitationCommands::RECIPIENT, $content, $name);
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function inbox(stdClass $command): array
    {
        $context = $this->service(TenantContext::class);
        $context->enter(self::ulid($command, 'tenant'));
        try {
            $connection = $this->service(Connection::class);

            return $this->service(TenantTransaction::class)->run(static fn(): array => $connection->fetchAllNumeric('SELECT id, type FROM inbox'));
        } finally {
            $context->reset();
        }
    }

    private static function ulid(stdClass $command, string $attribute): Ulid
    {
        $value = $command->{$attribute} ?? null;
        self::assertIsString($value);

        return Ulid::fromString($value);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}

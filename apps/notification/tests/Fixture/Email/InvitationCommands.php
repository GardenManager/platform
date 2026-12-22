<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Fixture\Email;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Secret\SecretSealer;
use GardenManager\Platform\Messaging\Testing\EventContract;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Commands on notification.send-email.v1 as the relay of another service publishes them, made from the example of the
 * contracts, each with an id and a secret of its own.
 */
final readonly class InvitationCommands
{
    public const string TOPIC = 'notification.send-email.v1';
    public const string TYPE = 'notification.invitation-email.send.v1';
    public const string RECIPIENT = 'invitee@example.com';
    /** The public key of NOTIFICATION_PRIVATE_KEY in .env.test. */
    public const string PUBLIC_KEY = 't3+hjv+kzGeEFuBhsP+Q1pYIiAVhDCq3FmolMUZ91HY=';
    public const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    /**
     * @param array<string, mixed> $data the data fields to change; null leaves one out
     * @param string|null          $link the link to seal in place of that of the token
     */
    public static function command(string $token, array $data = [], ?string $link = null): stdClass
    {
        $command = new EventContract(dirname(__DIR__, 5) . '/contracts/events', self::TYPE)->example();
        $command->id = new Ulid()->toBase32();
        $subject = new Ulid();
        $command->subject = $subject->toRfc4122();
        $command->tenant = new Ulid()->toBase32();
        $fields = [
            ...($command->data instanceof stdClass ? get_object_vars($command->data) : []),
            'recipient' => self::RECIPIENT,
            'sealedLink' => new SecretSealer(self::PUBLIC_KEY)->seal(self::TYPE, $subject, 'sealedLink', $link ?? self::link($token)),
            'expiresAt' => new DateTimeImmutable('+7 days +1 hour')->format(DATE_RFC3339),
            ...$data,
        ];
        $command->data = (object) array_filter($fields, static fn(mixed $value): bool => null !== $value);

        return $command;
    }

    public static function link(string $token): string
    {
        return 'https://app.example.com/invitation?token=' . $token . '&lang=en';
    }

    public static function record(stdClass $command, int $offset = 0): Record
    {
        $subject = $command->subject ?? null;
        $traceparent = $command->traceparent ?? null;

        return new Record(self::TOPIC, 0, $offset, is_string($subject) ? $subject : null, json_encode($command, JSON_THROW_ON_ERROR), ['traceparent' => is_string($traceparent) ? $traceparent : '']);
    }
}

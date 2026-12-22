<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxInvitationEmails;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Secret\SecretOpener;
use PHPUnit\Framework\Assert;
use stdClass;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The commands for the invitation emails of a user in the outbox of identity_test, their links opened as notification
 * opens them.
 */
final class InvitationEmailCommands
{
    /** The private key of NOTIFICATION_PUBLIC_KEY in .env.test. */
    private const string PRIVATE_KEY = 'tajRydmOVh03nz+fGBHsuSp/Cks5cIPa/sRVoSGXWXU=';
    private const string LINK = 'https://web.test/invitation?token=';

    /**
     * @return list<array{data: array<string, mixed>, token: string, version: int}> in the order they were written
     */
    public static function of(Uuid $senderId): array
    {
        $commands = [];
        foreach (TenancyRows::eventsOf($senderId, 'notification.send-email.v1') as $row) {
            Assert::assertSame(OutboxInvitationEmails::SEND, $row['type']);
            $payload = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
            Assert::assertInstanceOf(stdClass::class, $payload);
            Assert::assertInstanceOf(stdClass::class, $payload->data ?? null);
            $event = new ConsumedEvent(new Ulid(), $row['type'], null, Ulid::fromString($row['aggregateid']), 1, '', null, '', null, $payload->data, new Record('', 0, 0, null, null));
            $link = new SecretOpener(self::PRIVATE_KEY)->open($event, 'sealedLink');
            Assert::assertStringStartsWith(self::LINK, $link);
            $data = [];
            foreach (get_object_vars($payload->data) as $field => $value) {
                $data[(string) $field] = $value;
            }
            $commands[] = ['data' => $data, 'token' => substr($link, strlen(self::LINK)), 'version' => $row['aggregate_version']];
        }

        return $commands;
    }
}

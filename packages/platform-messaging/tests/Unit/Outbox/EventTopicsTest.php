<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Outbox;

use GardenManager\Platform\Messaging\Outbox\EventTopics;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventTopics::class)]
final class EventTopicsTest extends TestCase
{
    public const array CATALOG = [
        'audit.access.denied.v1' => 'audit.events.v1',
        'audit.authentication.recorded.v1' => 'audit.events.v1',
        'audit.cell-access.denied.v1' => 'audit.events.v1',
        'audit.cell-authentication.recorded.v1' => 'audit.events.v1',
        'audit.cell-data.changed.v1' => 'audit.events.v1',
        'audit.cell-permission.changed.v1' => 'audit.events.v1',
        'audit.cell-resource.read.v1' => 'audit.events.v1',
        'audit.data.changed.v1' => 'audit.events.v1',
        'audit.permission.changed.v1' => 'audit.events.v1',
        'audit.resource.read.v1' => 'audit.events.v1',
        'audit.sample.recorded.v1' => 'audit.events.v1',
        'identity.cell-operator.granted.v1' => 'identity.events.v1',
        'identity.group.changed.v1' => 'identity.events.v1',
        'identity.group.created.v1' => 'identity.events.v1',
        'identity.group.deleted.v1' => 'identity.events.v1',
        'identity.group.member-added.v1' => 'identity.events.v1',
        'identity.group.member-removed.v1' => 'identity.events.v1',
        'identity.invitation.accepted.v1' => 'identity.events.v1',
        'identity.invitation.created.v1' => 'identity.events.v1',
        'identity.invitation.resent.v1' => 'identity.events.v1',
        'identity.invitation.revoked.v1' => 'identity.events.v1',
        'identity.membership.changed.v1' => 'identity.events.v1',
        'identity.membership.created.v1' => 'identity.events.v1',
        'identity.membership.revoked.v1' => 'identity.events.v1',
        'identity.organization-admin.granted.v1' => 'identity.events.v1',
        'identity.organization-admin.revoked.v1' => 'identity.events.v1',
        'identity.organization.created.v1' => 'identity.events.v1',
        'identity.organization.deleted.v1' => 'identity.events.v1',
        'identity.role-assignment.created.v1' => 'identity.events.v1',
        'identity.role-assignment.deleted.v1' => 'identity.events.v1',
        'identity.role.changed.v1' => 'identity.events.v1',
        'identity.role.created.v1' => 'identity.events.v1',
        'identity.role.deleted.v1' => 'identity.events.v1',
        'identity.tenant.created.v1' => 'identity.events.v1',
        'identity.tenant.deleted.v1' => 'identity.events.v1',
        'identity.tenant.resumed.v1' => 'identity.events.v1',
        'identity.tenant.suspended.v1' => 'identity.events.v1',
        'notification.invitation-email.send.v1' => 'notification.send-email.v1',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/event-topics-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (is_file($this->directory . '/asyncapi.json')) {
            unlink($this->directory . '/asyncapi.json');
        }
        rmdir($this->directory);
    }

    public function testTheCatalogOfTheRepositoryPutsTheEventsOfEachServiceAndTheCommandsOfNotificationOnTheirTopics(): void
    {
        $topics = EventTopics::read(dirname(__DIR__, 5) . '/contracts/events');

        self::assertSame(self::CATALOG, $topics);
        self::assertSame('audit.events.v1', new EventTopics($topics)->of('audit.sample.recorded.v1'));
    }

    public function testAMessageOfTheComponentsCountsForEachChannelThatReferencesIt(): void
    {
        $this->catalog([
            'channels' => [
                'one' => ['address' => 'one.events.v1', 'messages' => [
                    'created' => ['name' => 'one.thing.created.v1'],
                    'shared' => ['$ref' => '#/components/messages/shared'],
                ]],
                'empty' => ['address' => 'one.events.v1.dlq'],
            ],
            'components' => ['messages' => ['shared' => ['name' => 'one.thing.shared.v1']]],
        ]);

        self::assertSame(['one.thing.created.v1' => 'one.events.v1', 'one.thing.shared.v1' => 'one.events.v1'], EventTopics::read($this->directory));
    }

    public function testTheDeadLetterChannelsCarryNoEventType(): void
    {
        $this->catalog([
            'channels' => [
                'one' => ['address' => 'one.events.v1', 'messages' => ['created' => ['name' => 'one.thing.created.v1']]],
                'oneDeadLetters' => ['address' => 'one.events.v1.dlq', 'messages' => ['deadLetter' => ['$ref' => '#/components/messages/deadLetter']]],
                'two' => ['address' => 'two.events.v1', 'messages' => ['created' => ['name' => 'two.thing.created.v1']]],
                'twoDeadLetters' => ['address' => 'two.events.v1.dlq', 'messages' => ['deadLetter' => ['$ref' => '#/components/messages/deadLetter']]],
            ],
            'components' => ['messages' => ['deadLetter' => ['name' => 'dead-letter']]],
        ]);

        self::assertSame(['one.thing.created.v1' => 'one.events.v1', 'two.thing.created.v1' => 'two.events.v1'], EventTopics::read($this->directory));
    }

    /**
     * @param array<mixed> $catalog
     */
    #[DataProvider('invalidCatalogs')]
    public function testAnInvalidCatalogIsRefused(array $catalog, string $message): void
    {
        $this->catalog($catalog);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains($message);

        EventTopics::read($this->directory);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidCatalogs(): iterable
    {
        yield 'no channels' => [['channels' => 'none'], 'has no channels'];
        yield 'no address' => [['channels' => ['one' => ['messages' => []]]], 'The channel "one" of the event catalog needs an address'];
        yield 'no name' => [['channels' => ['one' => ['address' => 'one', 'messages' => ['a' => ['title' => 'A']]]]], 'A message of the channel "one" of the event catalog has no name.'];
        yield 'broken reference' => [['channels' => ['one' => ['address' => 'one', 'messages' => ['a' => ['$ref' => '#/components/messages/a']]]]], 'The message reference "#/components/messages/a" of the event catalog leads nowhere.'];
        yield 'type on two topics' => [['channels' => [
            'one' => ['address' => 'one', 'messages' => ['a' => ['name' => 'x.y.z.v1']]],
            'two' => ['address' => 'two', 'messages' => ['a' => ['name' => 'x.y.z.v1']]],
        ]], 'The event type "x.y.z.v1" is on the topics one and two.'];
    }

    public function testAMissingCatalogIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('/asyncapi.json cannot be read.');

        EventTopics::read($this->directory);
    }

    public function testATypeOnNoChannelHasNoTopic(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('No channel of the event catalog carries the event type "audit.other.recorded.v1".');

        new EventTopics(['audit.sample.recorded.v1' => 'audit.events.v1'])->of('audit.other.recorded.v1');
    }

    /**
     * @param array<mixed> $catalog
     */
    private function catalog(array $catalog): void
    {
        file_put_contents($this->directory . '/asyncapi.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    }
}

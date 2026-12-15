<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Outbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Relay\OutboxRepository;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Skeleton\Tests\Fixture\Outbox\WriteSampleCommand;
use InvalidArgumentException;
use LogicException;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

#[CoversNothing]
final class OutboxEmitterTest extends WebTestCase
{
    private const string TYPE = 'audit.sample.recorded.v1';
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT = '00f067aa0ba902b7';

    public function testRequestCommitsStateAndOneEventWithTheServerSpan(): void
    {
        $client = self::createClient();
        $tenant = new Ulid();
        $spans = RecordedSpans::start();
        try {
            $client->request('POST', '/v1/tenants/' . $tenant . '/outbox-probe', server: [
                'HTTP_TRACEPARENT' => '00-' . self::TRACE . '-' . self::PARENT . '-01',
            ]);
            self::assertResponseIsSuccessful();
            $servers = array_values(array_filter($spans->spans(), static fn(SpanDataInterface $span): bool => $span->getKind() === SpanKind::KIND_SERVER));
            self::assertCount(1, $servers);
            $traceparent = '00-' . self::TRACE . '-' . $servers[0]->getSpanId() . '-01';
        } finally {
            $spans->stop();
        }

        $id = (string) $client->getResponse()->getContent();
        [$versions, $events] = $this->rows($tenant);
        self::assertSame([$id => 1], $versions);
        self::assertArrayHasKey($id, $versions);
        self::assertCount(1, $events);
        $row = $events[0];
        self::assertSame($tenant->toRfc4122(), $row['tenant_id'] ?? null);
        self::assertSame($id, $row['aggregateid'] ?? null);
        self::assertSame('sample', $row['aggregatetype'] ?? null);
        self::assertSame($versions[$id], $row['aggregate_version'] ?? null);
        self::assertSame(self::TYPE, $row['type'] ?? null);
        self::assertSame('audit.events.v1', $row['topic'] ?? null);
        self::assertIsInt($row['position'] ?? null);
        self::assertSame($traceparent, $row['traceparent'] ?? null);
        self::assertArrayHasKey('published_at', $row);
        self::assertNull($row['published_at']);
        self::assertNotNull($row['created_at'] ?? null);
        self::assertArrayHasKey('payload', $row);
        self::assertIsString($row['payload']);
        $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', self::TYPE)->assertProduced($event);
        self::assertIsString($event->id);
        self::assertSame($row['id'] ?? null, Ulid::fromString($event->id)->toRfc4122());
        self::assertSame($tenant->toBase32(), $event->tenant);
        self::assertSame('user:' . DevelopmentPrincipal::ID, $event->actor);
        self::assertObjectNotHasProperty('onbehalfof', $event);
        self::assertSame($traceparent, $event->traceparent);
        self::assertSame($id, $event->subject);
        self::assertSame($versions[$id], $event->aggregateversion);
        self::assertInstanceOf(stdClass::class, $event->data);
        self::assertSame(Ulid::fromString($id)->toBase32(), $event->data->resourceId);
        self::assertSame([[], []], $this->rows(new Ulid()));
    }

    public function testEachChangeCapturesItsNewVersionAndOnlyADelegatedServiceRepresentsAUser(): void
    {
        $tenant = $this->enterTenant();
        $id = new Ulid();
        foreach (['delegate', 'standalone'] as $index => $name) {
            $this->dispatch(new WriteSampleCommand(Principal::service($name), $tenant, $id));
            [$versions, $events] = $this->rows($tenant);
            self::assertSame([$id->toRfc4122() => $index + 1], $versions);
            self::assertCount($index + 1, $events);
            $latest = $events[$index] ?? [];
            $version = $versions[$id->toRfc4122()] ?? null;
            self::assertSame($version, $latest['aggregate_version'] ?? null);
            $payload = $latest['payload'] ?? null;
            self::assertIsString($payload);
            $event = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            self::assertSame($version, $event->aggregateversion);
            self::assertSame('service:' . $name, $event->actor);
            self::assertSame('00-' . self::TRACE . '-' . self::PARENT . '-00', $event->traceparent);
            if ($name === 'delegate') {
                self::assertSame('user:' . DevelopmentPrincipal::ID, $event->onbehalfof);
            } else {
                self::assertObjectNotHasProperty('onbehalfof', $event);
            }
        }
    }

    public function testNestedDataPassesTheContractAndIsStoredUnchanged(): void
    {
        $tenant = $this->enterTenant();
        $id = new Ulid();
        $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, $id, details: true));
        [, $events] = $this->rows($tenant);
        self::assertCount(1, $events);
        $payload = $events[0]['payload'] ?? null;
        self::assertIsString($payload);
        $event = json_decode($payload, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', self::TYPE)->assertProduced($event);
        self::assertEquals((object) [
            'resourceId' => $id->toBase32(),
            'details' => (object) ['reason' => 'Nested sample', 'labels' => ['first', 'second']],
        ], $event->data);
    }

    public function testTheAppRoleCannotChangeOrDeleteAnEvent(): void
    {
        $tenant = $this->enterTenant();
        $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid()));
        [, $before] = $this->rows($tenant);
        self::assertCount(1, $before);
        $id = $before[0]['id'] ?? null;
        $connection = $this->service(Connection::class);
        $attempts = [
            'update' => static fn(): int|string => $connection->update('outbox', ['published_at' => '2026-12-14 12:00:00+00'], ['id' => $id]),
            'delete' => static fn(): int|string => $connection->delete('outbox', ['id' => $id]),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $this->service(TenantTransaction::class)->run($attempt);
                self::fail('The app role could ' . $name . ' an outbox row.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $name);
            }
        }
        self::assertSame($before, $this->rows($tenant)[1]);
    }

    public function testFailureAfterEmissionRollsBackBothWritesAndLeavesNoCommandScope(): void
    {
        $tenant = $this->enterTenant();
        try {
            $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), fail: true));
            self::fail('Expected the handler to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Failed after emission.', $exception->getMessage());
        }
        self::assertSame([[], []], $this->rows($tenant));
        $this->expectExceptionMessageIsOrContains('active command transaction');
        $this->service(TenantTransaction::class)->run(fn() => $this->emitOutsideCommand());
    }

    public function testSchemaViolationRollsBackTheStateChange(): void
    {
        $tenant = $this->enterTenant();
        try {
            $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), invalid: true));
            self::fail('Expected a producer contract violation.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('unexpected', $exception->getMessage());
        }
        self::assertSame([[], []], $this->rows($tenant));
    }

    public function testNoTransaction(): void
    {
        $this->enterTenant();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('active command transaction');
        $this->emitOutsideCommand();
    }

    public function testAnOpenTenantTransactionAloneIsNotACommand(): void
    {
        $this->enterTenant();
        $this->expectExceptionMessageIsOrContains('active command transaction');
        $this->service(TenantTransaction::class)->run(fn() => $this->emitOutsideCommand());
    }

    public function testMissingSpanAbortsTheCommand(): void
    {
        $tenant = $this->enterTenant();
        $this->expectExceptionMessageIsOrContains('valid trace context');
        $this->service(CommandBus::class)->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid()));
    }

    public function testReplacingTheCommandTransactionOrItsSavepointCannotEmit(): void
    {
        $tenant = $this->enterTenant();
        $command = new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), replaceTransaction: true);
        $attempt = function () use ($command): void {
            try {
                $this->dispatch($command);
                self::fail('An event escaped its original transaction.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('active command transaction', $exception->getMessage());
            }
        };
        $attempt();
        $this->service(TenantTransaction::class)->run($attempt);
        self::assertSame([[], []], $this->rows($tenant));
    }

    public function testAnInnerSavepointCanEmitWithinTheOriginalCommand(): void
    {
        $tenant = $this->enterTenant();
        $id = new Ulid();
        $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, $id, nested: true));
        [$versions, $events] = $this->rows($tenant);
        self::assertSame([$id->toRfc4122() => 1], $versions);
        self::assertCount(1, $events);
    }

    public function testASecondEventOfTheSameAggregateVersionRollsBackTheCommand(): void
    {
        $tenant = $this->enterTenant();
        try {
            $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), repeat: true));
            self::fail('The outbox accepted two events of one aggregate version.');
        } catch (UniqueConstraintViolationException $exception) {
            self::assertStringContainsString('outbox_aggregate_version', $exception->getMessage());
        }
        self::assertSame([[], []], $this->rows($tenant));
    }

    public function testTheRelayReadsTheEventsOfEveryTenantInTheOrderTheyWereWrittenAndClearsThem(): void
    {
        $first = new Ulid();
        $second = new Ulid();
        $aggregate = new Ulid();
        foreach ([[$first, $aggregate], [$second, new Ulid()], [$first, $aggregate]] as [$tenant, $id]) {
            $context = $this->service(TenantContext::class);
            $context->reset();
            $context->enter($tenant);
            $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, $id));
        }
        $written = [...$this->rows($first)[1], ...$this->rows($second)[1]];
        usort($written, static fn(array $one, array $other): int => $one['position'] <=> $other['position']);
        $ids = array_column($written, 'id');
        self::assertCount(3, $ids);

        $outbox = $this->service(OutboxRepository::class);
        $pending = array_values(array_filter($outbox->pending(1000), static fn(PendingEvent $event): bool => in_array($event->id, $ids, true)));

        self::assertSame($ids, array_map(static fn(PendingEvent $event): string => $event->id, $pending));
        self::assertSame([$aggregate->toRfc4122(), $aggregate->toRfc4122()], array_map(static fn(PendingEvent $event): string => $event->key, [$pending[0] ?? self::fail(), $pending[2] ?? self::fail()]));
        self::assertSame(['audit.events.v1'], array_values(array_unique(array_map(static fn(PendingEvent $event): string => $event->topic, $pending))));
        $positions = array_map(static fn(PendingEvent $event): int => $event->position, $pending);
        if ([] === $positions) {
            self::fail('The relay read none of the events.');
        }
        $outbox->markPublished($positions);
        $outbox->deletePublished();
        self::assertSame([], $this->rows($first)[1]);
        self::assertSame([], $this->rows($second)[1]);
    }

    public function testTheRelayIsACommandOfTheConsole(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel ?? self::fail('No kernel.'));

        self::assertSame('outbox:relay', $application->find('outbox:relay')->getName());
    }

    private function emitOutsideCommand(): Ulid
    {
        return $this->service(OutboxEmitter::class)->emit(self::TYPE, new Ulid(), 1, []);
    }

    private function dispatch(WriteSampleCommand $command): void
    {
        $scope = Span::wrap(SpanContext::create(self::TRACE, self::PARENT))->activate();
        try {
            $this->service(CommandBus::class)->dispatch($command);
        } finally {
            $scope->detach();
        }
    }

    private function enterTenant(): Ulid
    {
        $tenant = new Ulid();
        $this->service(TenantContext::class)->enter($tenant);

        return $tenant;
    }

    /** @return array{array<array-key, mixed>, list<array<string, mixed>>} */
    private function rows(Ulid $tenant): array
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enter($tenant);
        $connection = $this->service(Connection::class);

        return $this->service(TenantTransaction::class)->run(static fn(): array => [
            $connection->fetchAllKeyValue('SELECT id, version FROM outbox_sample'),
            $connection->fetchAllAssociative('SELECT * FROM outbox ORDER BY id'),
        ]);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}

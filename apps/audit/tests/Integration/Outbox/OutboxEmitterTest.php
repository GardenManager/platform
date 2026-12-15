<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\Outbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Audit\Tests\Fixture\Outbox\EmitScopedEventCommand;
use GardenManager\Audit\Tests\Fixture\Outbox\EmitScopedEventCommandHandler;
use GardenManager\Audit\Tests\Fixture\Outbox\WriteSampleCommand;
use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Outbox\EventTooLarge;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Relay\OutboxRepository;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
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
        $user = TestUser::create();
        TestUser::allow(self::getContainer(), $user->principal, 'can_write_samples', $tenant);
        $spans = RecordedSpans::start();
        try {
            $client->request('POST', '/v1/tenants/' . $tenant . '/outbox-probe', server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $user->accessToken,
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
        self::assertSame((string) $user->principal, $event->actor);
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

    public function testAnEventOfTheLargestSizeIsStoredAsTheJsonItWasEncodedTo(): void
    {
        $reason = $this->reasonOfTheLargestEvent();
        $tenant = $this->enterTenant();
        $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), reason: str_repeat('x', $reason)));
        [, $events] = $this->rows($tenant);
        self::assertCount(1, $events);
        $payload = $events[0]['payload'] ?? null;
        self::assertIsString($payload);
        self::assertSame(OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, strlen($payload));
        self::assertStringStartsWith('{"specversion":"1.0","type":"' . self::TYPE . '","source":"urn:gm:audit","subject":', $payload);
    }

    public function testALargerEventFailsTheCommandAndCommitsNeitherTheStateNorTheEvent(): void
    {
        $reason = $this->reasonOfTheLargestEvent() + 1;
        $tenant = $this->enterTenant();
        try {
            $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), reason: str_repeat('x', $reason)));
            self::fail('The outbox took an event larger than the limit.');
        } catch (EventTooLarge $exception) {
            self::assertSame(['event_type' => self::TYPE, 'bytes' => OutboxEmitter::DEFAULT_MAX_EVENT_BYTES + 1, 'limit' => OutboxEmitter::DEFAULT_MAX_EVENT_BYTES], $exception->context());
        }
        self::assertSame([[], []], $this->rows($tenant));
    }

    public function testARequestWhoseEventIsTooLargeIsTheProblemEventTooLargeAndCommitsNothing(): void
    {
        $client = self::createClient();
        $tenant = new Ulid();
        $user = TestUser::create();
        TestUser::allow(self::getContainer(), $user->principal, 'can_write_samples', $tenant);
        $spans = RecordedSpans::start();
        try {
            $client->request('POST', '/v1/tenants/' . $tenant . '/outbox-probe?reason=' . OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $user->accessToken,
            ]);
        } finally {
            $spans->stop();
        }

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame(['event-too-large', 'Event too large', 422], [$problem['type'] ?? null, $problem['title'] ?? null, $problem['status'] ?? null]);
        self::assertSame([[], []], $this->rows($tenant));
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
        TestUser::allow(self::getContainer(), Principal::service('probe'), 'can_write_samples', $tenant);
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
        usort($written, static fn(array $one, array $other): int => ($one['position'] ?? 0) <=> ($other['position'] ?? 0));
        $ids = array_column($written, 'id');
        self::assertCount(3, $ids);

        $outbox = $this->service(OutboxRepository::class);
        $pending = array_values(array_filter($outbox->pending(1000), static fn(PendingEvent $event): bool => in_array($event->id, $ids, true)));

        self::assertSame($ids, array_map(static fn(PendingEvent $event): string => $event->id, $pending));
        self::assertSame([$aggregate->toRfc4122(), $aggregate->toRfc4122()], array_map(static fn(PendingEvent $event): string => $event->key, [$pending[0] ?? self::fail(), $pending[2] ?? self::fail()]));
        self::assertSame(['audit.events.v1'], array_values(array_unique(array_map(static fn(PendingEvent $event): string => $event->topic, $pending))));
        $outbox->markPublished(array_map(static fn(PendingEvent $event): int => $event->position, $pending));
        $outbox->deletePublished();
        self::assertSame([], $this->rows($first)[1]);
        self::assertSame([], $this->rows($second)[1]);
    }

    public function testAFactOfTheCellIsWrittenWithoutATenantShowsOnlyOutsideEveryTenantAndReachesTheRelay(): void
    {
        $this->leaveTenants();
        $id = new Ulid();
        $this->dispatch(new EmitScopedEventCommand(Principal::service('probe'), null, $id));

        $rows = array_values(array_filter($this->events(null), static fn(array $row): bool => ($row['aggregateid'] ?? null) === $id->toRfc4122()));
        self::assertCount(1, $rows);
        self::assertArrayHasKey('tenant_id', $rows[0]);
        self::assertNull($rows[0]['tenant_id']);
        self::assertSame('identity.events.v1', $rows[0]['topic'] ?? null);
        $payload = $rows[0]['payload'] ?? null;
        self::assertIsString($payload);
        $event = json_decode($payload, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', EmitScopedEventCommandHandler::CELL_TYPE)->assertProduced($event);
        self::assertObjectNotHasProperty('tenant', $event);
        self::assertSame([], $this->events(new Ulid()));
        $pending = array_filter($this->service(OutboxRepository::class)->pending(1000), static fn(PendingEvent $pending): bool => $pending->key === $id->toRfc4122());
        self::assertCount(1, $pending);
    }

    public function testAFactOfTheCellCannotBeEmittedInsideATenant(): void
    {
        $tenant = $this->enterTenant();
        try {
            $this->dispatch(new EmitScopedEventCommand(Principal::service('probe'), null, new Ulid()));
            self::fail('A fact of the cell was emitted inside a tenant.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('A fact of the cell cannot be emitted inside the tenant ' . $tenant, $exception->getMessage());
        }
        self::assertSame([], $this->events($tenant));
    }

    public function testInsideATenantOnlyAnEventOfThatTenantCanBeNamed(): void
    {
        $tenant = $this->enterTenant();
        $this->dispatch(new EmitScopedEventCommand(Principal::service('probe'), $tenant, new Ulid()));
        self::assertCount(1, $this->events($tenant));

        $other = new Ulid();
        $this->service(TenantContext::class)->reset();
        $this->service(TenantContext::class)->enter($tenant);
        try {
            $this->dispatch(new EmitScopedEventCommand(Principal::service('probe'), $other, new Ulid()));
            self::fail('An event of another tenant was emitted inside a tenant.');
        } catch (LogicException $exception) {
            self::assertStringContainsString(sprintf('An event of the tenant %s cannot be emitted inside the tenant %s', $other, $tenant), $exception->getMessage());
        }
        self::assertSame([], $this->events($other));
    }

    public function testOutsideEveryTenantTheOutboxOfTheTemplateRefusesAnEventOfATenant(): void
    {
        $this->leaveTenants();
        $tenant = new Ulid();
        try {
            $this->dispatch(new EmitScopedEventCommand(Principal::service('probe'), $tenant, new Ulid()));
            self::fail('The outbox took an event of a tenant outside every tenant.');
        } catch (DriverException $exception) {
            self::assertSame('42501', $exception->getSQLState());
        }
        self::assertSame([], $this->events($tenant));
    }

    public function testTheRelayIsACommandOfTheConsole(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel ?? self::fail('No kernel.'));

        self::assertSame('outbox:relay', $application->find('outbox:relay')->getName());
    }

    /**
     * The length of the reason that makes the event of a new sample of the principal probe exactly as long as the limit.
     */
    private function reasonOfTheLargestEvent(): int
    {
        $tenant = $this->enterTenant();
        $this->dispatch(new WriteSampleCommand(Principal::service('probe'), $tenant, new Ulid(), reason: ''));
        $payload = $this->rows($tenant)[1][0]['payload'] ?? null;
        self::assertIsString($payload);
        $this->service(TenantContext::class)->reset();

        return OutboxEmitter::DEFAULT_MAX_EVENT_BYTES - strlen($payload);
    }

    private function emitOutsideCommand(): Ulid
    {
        return $this->service(OutboxEmitter::class)->emit(self::TYPE, new Ulid(), 1, []);
    }

    private function dispatch(Command $command): void
    {
        if ($command instanceof WriteSampleCommand) {
            TestUser::allow(self::getContainer(), $command->principal, 'can_write_samples', $command->tenantId);
        }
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

    private function leaveTenants(): void
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enterTenantLess('The outbox test', 'It writes and reads the facts of the cell.');
    }

    /**
     * The outbox rows that a transaction of $tenant, or outside every tenant, sees.
     *
     * @return list<array<string, mixed>>
     */
    private function events(?Ulid $tenant): array
    {
        if (null === $tenant) {
            $this->leaveTenants();
        } else {
            $context = $this->service(TenantContext::class);
            $context->reset();
            $context->enter($tenant);
        }
        $connection = $this->service(Connection::class);

        return $this->service(TenantTransaction::class)->run(static fn(): array => $connection->fetchAllAssociative('SELECT * FROM outbox ORDER BY id'));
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

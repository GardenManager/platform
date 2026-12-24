<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration\Access;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Audit\Access\DenialCount;
use GardenManager\Platform\Audit\Access\DenialLimit;
use GardenManager\Platform\Audit\Access\DenialMetrics;
use GardenManager\Platform\Audit\Access\DeniedAccessRecorder;
use GardenManager\Platform\Audit\Access\RecordDeniedAccessCommand;
use GardenManager\Platform\Audit\Access\RecordDeniedAccessCommandHandler;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\ScopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Redis;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Denied requests of a tenant reach the outbox as audit.access.denied.v1 in a transaction of their own, with the trace
 * of their request, up to the limit of a principal in a tenant per minute; nothing else does, and a failure to record
 * leaves the answer alone.
 */
#[CoversClass(DeniedAccessRecorder::class)]
#[CoversClass(DenialLimit::class)]
#[CoversClass(DenialCount::class)]
#[CoversClass(DenialMetrics::class)]
#[CoversClass(RecordDeniedAccessCommand::class)]
#[CoversClass(RecordDeniedAccessCommandHandler::class)]
final class DeniedAccessRecorderTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN = '00f067aa0ba902b7';
    private const string ROUTE = 'tenant_rename';

    private Ulid $tenantId;
    private ?ScopeInterface $span = null;

    protected function setUp(): void
    {
        Tables::create();
        CapturedLog::clear();
        $this->tenantId = new Ulid();
        $this->span = Span::wrap(SpanContext::create(self::TRACE, self::SPAN, TraceFlags::SAMPLED))->activate();
    }

    protected function tearDown(): void
    {
        $this->span?->detach();
        $this->span = null;
        parent::tearDown();
    }

    public function testTheDenialOfThePermissionOfAMessageIsRecordedInItsTenantWithTheTraceOfItsRequest(): void
    {
        $denied = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'mallory'));

        $this->deny(new PermissionDenied($denied, 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand'));

        $events = Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED);
        self::assertCount(1, $events);
        $event = $events[0]['event'];
        self::assertSame($this->tenantId->toRfc4122(), $events[0]['tenant_id']);
        self::assertSame((string) $denied, $event->actor);
        self::assertSame('00-' . self::TRACE . '-' . self::SPAN . '-01', $event->traceparent);
        self::assertEquals((object) [
            'permission' => 'can_manage_tenant',
            'object' => 'tenant:' . $this->tenantId->toBase32(),
            'deniedBy' => 'permission',
            'route' => self::ROUTE,
            'messageClass' => 'App\Tenancy\RenameTenantCommand',
        ], $event->data);
        self::assertContract($event);
        self::assertFalse($this->transaction()->isOpen(), 'The transaction of the denial ended.');
    }

    public function testARefusalOfTheMembershipGateIsRecordedForThePrincipalOfTheRequest(): void
    {
        $this->deny(TenantAccessRevoked::tenant($this->tenantId, 'can_view_tenant'));

        $events = Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED);
        self::assertCount(1, $events);
        self::assertSame((string) $this->principal(), $events[0]['event']->actor);
        self::assertEquals((object) [
            'permission' => 'can_view_tenant',
            'object' => 'tenant:' . $this->tenantId->toBase32(),
            'deniedBy' => 'membership-gate',
            'route' => self::ROUTE,
        ], $events[0]['event']->data);
        self::assertContract($events[0]['event']);
    }

    public function testADenialOfTheVoterThatNamesThePermissionAndItsObjectIsRecorded(): void
    {
        $denial = new AccessDeniedException();
        $denial->setAttributes(['can_view_audit_log']);
        $denial->setSubject($this->tenant());

        $this->deny($denial);

        $events = Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED);
        self::assertCount(1, $events);
        self::assertSame((string) $this->principal(), $events[0]['event']->actor);
        self::assertEquals((object) [
            'permission' => 'can_view_audit_log',
            'object' => 'tenant:' . $this->tenantId->toBase32(),
            'deniedBy' => 'voter',
            'route' => self::ROUTE,
        ], $events[0]['event']->data);
        self::assertContract($events[0]['event']);
    }

    public function testNothingButADenialOfAMainRequestIsRecorded(): void
    {
        $firewall = new AccessDeniedException();
        $firewall->setAttributes(['IS_AUTHENTICATED']);
        $firewall->setSubject(new Request());
        $denied = new PermissionDenied($this->principal(), 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand');

        $this->deny(new RuntimeException('Something else failed.'));
        $this->deny($firewall);
        $this->deny($denied, HttpKernelInterface::SUB_REQUEST);
        $this->deny($denied, route: null);
        $this->deny($firewall, tenant: false);

        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::CELL_ACCESS_DENIED));
        self::assertSame([], CapturedLog::messages('warning'));
        self::assertSame([], CapturedLog::messages('error'));
    }

    public function testADenialOutsideEveryTenantIsRecordedInTheAuditLogOfTheCell(): void
    {
        $organization = new ObjectReference('organization', new Ulid());

        $this->deny(new PermissionDenied($this->principal(), 'can_create_tenant', $organization, 'App\Tenancy\CreateTenantCommand'), route: 'create_tenant', tenant: false);

        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        $events = Tables::outboxEvents(AccessAuditEmitter::CELL_ACCESS_DENIED);
        self::assertCount(1, $events);
        self::assertNull($events[0]['tenant_id']);
        self::assertSame((string) $this->principal(), $events[0]['event']->actor);
        self::assertEquals((object) [
            'permission' => 'can_create_tenant',
            'object' => 'organization:' . $organization->id->toBase32(),
            'deniedBy' => 'permission',
            'route' => 'create_tenant',
            'messageClass' => 'App\Tenancy\CreateTenantCommand',
        ], $events[0]['event']->data);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AccessAuditEmitter::CELL_ACCESS_DENIED)->assertProduced($events[0]['event']);
        self::assertFalse($this->transaction()->isOpen(), 'The transaction of the denial ended.');
    }

    public function testTheDenialsOutsideEveryTenantHaveALimitOfTheirOwnAndCountForThePrincipal(): void
    {
        self::mockTime('2026-12-24 12:00:05');
        $principal = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), (string) new Ulid()));
        $denied = new PermissionDenied($principal, 'can_create_tenant', new ObjectReference('organization', new Ulid()), 'App\Tenancy\CreateTenantCommand');

        for ($request = 0; $request < DenialLimit::TENANT_LIMIT + 3; ++$request) {
            $this->deny($denied, tenant: false);
        }
        for ($request = 0; $request < DenialLimit::PRINCIPAL_LIMIT; ++$request) {
            $tenant = new Ulid();
            $this->deny(new PermissionDenied($principal, 'can_manage_tenant', new ObjectReference('tenant', $tenant), 'App\Tenancy\RenameTenantCommand'), tenant: $tenant);
        }

        self::assertCount(DenialLimit::TENANT_LIMIT, Tables::outboxEvents(AccessAuditEmitter::CELL_ACCESS_DENIED));
        self::assertCount(DenialLimit::PRINCIPAL_LIMIT - DenialLimit::TENANT_LIMIT - 3, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        self::assertSame(
            sprintf('%s was denied more than %d requests outside every tenant in a minute; the audit log records no more of them in this minute.', $principal, DenialLimit::TENANT_LIMIT),
            CapturedLog::messages('warning')[0] ?? null,
        );
    }

    public function testTheAuditLogRecordsTheFirstDenialsOfAPrincipalInATenantInAMinuteAndCountsTheRest(): void
    {
        self::mockTime('2026-12-21 12:00:05');
        $denied = new PermissionDenied($this->principal(), 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand');
        $otherTenant = new Ulid();

        for ($request = 0; $request < DenialLimit::TENANT_LIMIT + 3; ++$request) {
            $this->deny($denied);
        }
        $this->deny(new PermissionDenied($this->principal(), 'can_manage_tenant', new ObjectReference('tenant', $otherTenant), 'App\Tenancy\RenameTenantCommand'), tenant: $otherTenant);

        self::assertCount(DenialLimit::TENANT_LIMIT + 1, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED), 'The limit holds for each tenant of its own.');
        self::assertSame(
            [sprintf('%s was denied more than %d requests of the tenant in a minute; the audit log records no more of them in this minute.', $this->principal(), DenialLimit::TENANT_LIMIT)],
            CapturedLog::messages('warning'),
        );

        self::mockTime('2026-12-21 12:01:00');
        $this->deny($denied);
        self::assertCount(DenialLimit::TENANT_LIMIT + 2, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED), 'The next minute records again.');
    }

    public function testTheAuditLogRecordsNoMoreDenialsOfAPrincipalInAMinuteThanItsLimitAcrossTenants(): void
    {
        self::mockTime('2026-12-21 12:00:05');
        $principal = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), (string) new Ulid()));

        for ($request = 0; $request < DenialLimit::PRINCIPAL_LIMIT + 5; ++$request) {
            $tenant = new Ulid();
            $this->deny(new PermissionDenied($principal, 'can_manage_tenant', new ObjectReference('tenant', $tenant), 'App\Tenancy\RenameTenantCommand'), tenant: $tenant);
        }

        self::assertCount(DenialLimit::PRINCIPAL_LIMIT, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED), 'A tenant of its own for each denial raises no limit of the principal.');
        self::assertSame(
            [sprintf('%s was denied more than %d requests in a minute; the audit log records no more of them in this minute.', $principal, DenialLimit::PRINCIPAL_LIMIT)],
            CapturedLog::messages('warning'),
        );
    }

    public function testTheChangesTheDeniedRequestLeftInTheEntityManagerDoNotCommitWithTheRecord(): void
    {
        $garden = new Garden(new Ulid(), 'Left by the denied request');
        $this->service(EntityManagerInterface::class)->persist($garden);

        $this->deny(new PermissionDenied($this->principal(), 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand'));

        self::assertCount(1, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        $system = Tables::system();
        try {
            self::assertFalse($system->fetchOne('SELECT id FROM audit_garden WHERE id = ?', [$garden->id->toRfc4122()]));
        } finally {
            $system->close();
        }
    }

    public function testWithValkeyUnreachableADenialIsRecordedWithAWarning(): void
    {
        $unreachable = RedisAdapter::createConnection('redis://127.0.0.1:9', ['lazy' => true, 'timeout' => 1]);
        self::assertInstanceOf(Redis::class, $unreachable);
        $recorder = new DeniedAccessRecorder(
            $this->context(),
            $this->service(CurrentPrincipal::class),
            $this->transaction(),
            $this->service(CommandBus::class),
            new DenialLimit($unreachable, self::mockTime()),
            $this->service(DenialMetrics::class),
            $this->service(ManagerRegistry::class),
            $this->service(LoggerInterface::class),
        );

        $this->deny(new PermissionDenied($this->principal(), 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand'), recorder: $recorder);

        self::assertCount(1, Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        self::assertSame([sprintf('Valkey did not count the denial of %s; the audit log records it without the limit.', $this->principal())], CapturedLog::messages('warning'));
    }

    public function testADenialThatCannotBeRecordedIsLoggedAndLeavesTheAnswerToTheRequest(): void
    {
        $this->span?->detach();
        $this->span = null;

        $event = $this->deny(new PermissionDenied($this->principal(), 'can_manage_tenant', $this->tenant(), 'App\Tenancy\RenameTenantCommand'));

        self::assertNull($event->getResponse());
        self::assertInstanceOf(PermissionDenied::class, $event->getThrowable());
        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED));
        self::assertSame([sprintf('The audit log could not record that %s was denied can_manage_tenant on tenant:%s.', $this->principal(), $this->tenantId)], CapturedLog::messages('error'));
        self::assertFalse($this->transaction()->isOpen(), 'The failed transaction rolled back.');
    }

    /**
     * Lets the recorder see $exception fail a request of the route, inside the tenant of the test or $tenant, or outside
     * every tenant for false.
     */
    private function deny(Throwable $exception, int $type = HttpKernelInterface::MAIN_REQUEST, ?string $route = self::ROUTE, Ulid|false|null $tenant = null, ?DeniedAccessRecorder $recorder = null): ExceptionEvent
    {
        $request = new Request();
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }
        $context = $this->context();
        $context->reset();
        if (false === $tenant) {
            $context->enterTenantLess('The test', 'It denies a request outside every tenant.');
        } else {
            $context->enter($tenant ?? $this->tenantId);
        }
        $event = new ExceptionEvent(self::$kernel ?? self::bootKernel(), $request, $type, $exception);
        try {
            ($recorder ?? $this->service(DeniedAccessRecorder::class))($event);
        } finally {
            $context->reset();
        }

        return $event;
    }

    private function tenant(): ObjectReference
    {
        return new ObjectReference('tenant', $this->tenantId);
    }

    private function principal(): Principal
    {
        return $this->service(CurrentPrincipal::class)->get();
    }

    private function context(): TenantContext
    {
        return $this->service(TenantContext::class);
    }

    private function transaction(): TenantTransaction
    {
        return $this->service(TenantTransaction::class);
    }

    private static function assertContract(stdClass $event): void
    {
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AccessAuditEmitter::ACCESS_DENIED)->assertProduced($event);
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

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}

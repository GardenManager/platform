<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Workflow;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tests\Fixture\Workflow\ProbeCommand;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use GardenManager\Platform\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\Context\ScopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The workflow starts of identity through the tenant connection of the app role.
 */
#[CoversClass(WorkflowStarts::class)]
final class WorkflowStartsTest extends KernelTestCase
{
    private const array ROW = [
        'workflow_type' => 'start-probe',
        'workflow_id' => 'start-probe/x',
        'task_queue' => 'identity',
        'input' => '[]',
        'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        'created_at' => '2026-12-25 12:00:00+00',
        'next_attempt_at' => '2026-12-25 12:00:00+00',
    ];

    private RecordedSpans $spans;
    private ScopeInterface $scope;

    protected function setUp(): void
    {
        $this->spans = RecordedSpans::start();
        $this->scope = Globals::tracerProvider()->getTracer('test')->spanBuilder('test')->startSpan()->activate();
    }

    protected function tearDown(): void
    {
        $this->scope->detach();
        $this->spans->stop();
        parent::tearDown();
    }

    public function testACommandThatCreatesATenantOutsideEveryTenantLeavesTheStartOfItsWorkflow(): void
    {
        [$tenant, $probe] = [new Ulid(), new Ulid()];

        $this->inTenant(null, fn() => $this->dispatch($tenant, $probe));

        $rows = $this->inTenant($tenant, fn(): array => $this->connection()->fetchAllAssociative('SELECT workflow_type, workflow_id, task_queue, input, refusals, next_attempt_at = created_at AS due, substr(traceparent, 1, 36) AS trace FROM workflow_start'));
        self::assertSame([[
            'workflow_type' => 'start-probe',
            'workflow_id' => 'start-probe/' . $probe,
            'task_queue' => 'identity',
            'input' => sprintf('["%s","%s"]', $tenant, $probe),
            'refusals' => 0,
            'due' => true,
            'trace' => '00-' . \OpenTelemetry\API\Trace\Span::getCurrent()->getContext()->getTraceId() . '-',
        ]], $rows);
    }

    public function testACommandThatFailsAfterItAskedLeavesNone(): void
    {
        $tenant = new Ulid();

        try {
            $this->inTenant(null, fn() => $this->dispatch($tenant, new Ulid(), fail: true));
            self::fail('The handler did not throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('The handler fails on request.', $exception->getMessage());
        }

        self::assertSame(0, $this->inTenant($tenant, $this->starts(...)));
    }

    public function testInsideATenantOnlyItsOwnWorkflowsStart(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('cannot be started inside the tenant');

        $this->inTenant(new Ulid(), fn() => $this->dispatch(new Ulid(), new Ulid(), event: false));
    }

    public function testOutsideACommandNothingStarts(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('requires an active command transaction');

        $tenant = new Ulid();
        $this->inTenant($tenant, fn(): Ulid => $this->workflows()->enqueue($tenant, 'start-probe', 'start-probe/' . $tenant));
    }

    #[TestWith(['Start-Probe', 'Start-Probe/1'])]
    #[TestWith(['start-probe', 'start-probe'])]
    #[TestWith(['start-probe', 'start-probe/'])]
    #[TestWith(['start-probe', 'other/1'])]
    #[TestWith(['start-probe', 'start-probe/ada@example.com'])]
    #[TestWith(['start-probe', "start-probe/1\n"])]
    public function testAWorkflowIdNamesItsTypeAndIdsOnly(string $type, string $id): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->workflows()->enqueue(new Ulid(), $type, $id);
    }

    public function testAStartShowsInItsTenantOnly(): void
    {
        $tenant = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert($tenant));

        self::assertSame(1, $this->inTenant($tenant, $this->starts(...)));
        self::assertSame(0, $this->inTenant(new Ulid(), $this->starts(...)));
        self::assertSame(0, $this->inTenant(null, $this->starts(...)));
    }

    public function testTheAppRoleWritesNoStartOfAnotherTenantAndChangesNone(): void
    {
        $tenant = new Ulid();
        $this->inTenant($tenant, fn(): int|string => $this->insert($tenant));
        $attempts = [
            'insert into another tenant' => fn(): int|string => $this->insert(new Ulid()),
            'update' => fn(): int|string => $this->connection()->update('workflow_start', ['task_queue' => 'audit'], ['tenant_id' => $tenant->toRfc4122()]),
            'delete' => fn(): int|string => $this->connection()->delete('workflow_start', ['tenant_id' => $tenant->toRfc4122()]),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $this->inTenant($tenant, $attempt);
                self::fail('The app role could ' . $name . '.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $name);
            }
        }
    }

    private function dispatch(Ulid $tenant, Ulid $probe, bool $fail = false, bool $event = true): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        self::assertInstanceOf(CommandBus::class, $commands);
        $commands->dispatch(new ProbeCommand(Principal::service('identity'), $tenant, $probe, fail: $fail, event: $event));
    }

    private function insert(Ulid $tenant): int|string
    {
        return $this->connection()->insert('workflow_start', self::ROW + ['tenant_id' => $tenant->toRfc4122(), 'id' => new Ulid()->toRfc4122()]);
    }

    private function starts(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM workflow_start');
        self::assertIsInt($count);

        return $count;
    }

    private function workflows(): WorkflowStarts
    {
        $workflows = self::getContainer()->get(WorkflowStarts::class);
        self::assertInstanceOf(WorkflowStarts::class, $workflows);

        return $workflows;
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenant, Closure $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}

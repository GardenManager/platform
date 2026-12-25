<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Workflow;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Application\Command\CreateTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommand;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Console\ProvisionTenantCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantProvisioningSteps;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\WorkflowTenantProvisioning;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\ActingPrincipal;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Temporal\Activity\StepFailed;
use GardenManager\Platform\Temporal\Activity\StepUnavailable;
use GardenManager\Platform\Temporal\Activity\TenantStep;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The activities of the provisioning in the worker of the kernel, on the test database as the app role and the OpenFGA of
 * the test run. make test-tenant-provisioning runs them as a workflow.
 */
#[CoversClass(TenantProvisioningSteps::class)]
#[CoversClass(TenantStep::class)]
#[CoversClass(WorkflowTenantProvisioning::class)]
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(ProvisionTenantCommand::class)]
final class TenantProvisioningStepsTest extends KernelTestCase
{
    use RecordsSpans;

    private const array FORWARD = Provisioning::STEPS;
    private const array COMPENSATION = ['remove-default-roles', 'revoke-access', 'fail'];
    private const string NAME = 'Plots of jo@example.com';

    private Uuid $founder;
    private Ulid $organization;
    private Ulid $tenant;
    private ?string $apiUrl = null;

    protected function setUp(): void
    {
        $this->founder = Uuid::v5(Uuid::v4(), 'founder');
        $this->organization = StoredTenants::organization(self::getContainer(), $this->founder);
        $this->tenant = Tenant::newId();
        $this->createTenant();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        self::owner()->executeStatement('ALTER TABLE role DROP CONSTRAINT IF EXISTS no_default_roles');
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testTheStepsProvisionTheTenantOnceHoweverOftenTheWorkflowCallsEach(): void
    {
        $twice = array_merge(...array_map(static fn(string $step): array => [$step, $step], self::FORWARD));

        self::assertSame([true, true, ...array_fill(0, 8, (string) $this->tenant)], $this->work(...$twice)->results());

        self::assertSame('active', $this->tenantStatus());
        self::assertSame([['user_id' => $this->founder->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($this->tenant->toRfc4122()));
        $roles = TenancyRows::defaultRolesOf($this->tenant);
        self::assertSame($this->grants($roles), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
        foreach ($roles as $role) {
            self::assertSame([sprintf('role:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant, $role)], TupleReads::of(self::getContainer(), sprintf('role:%s/%s', $this->tenant, $role)));
        }
        self::assertSame(
            [OutboxTenancyEvents::TENANT_CREATED, OutboxTenancyEvents::MEMBERSHIP_CREATED, OutboxTenancyEvents::ROLE_CREATED, OutboxTenancyEvents::ROLE_CREATED],
            $this->eventsOfIdentity(),
        );
        self::assertCount(6, $this->ofType('audit.permission.changed.v1'));
        self::assertSame([], CapturedLog::messages('warning'));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function steps(): iterable
    {
        foreach (self::FORWARD as $number => $step) {
            yield sprintf('%d %s', $number + 1, $step) => [array_slice(self::FORWARD, 0, $number), $step];
        }
        foreach (self::COMPENSATION as $number => $step) {
            yield 'undo ' . $step => [[...array_slice(self::FORWARD, 0, 4), ...array_slice(self::COMPENSATION, 0, $number)], $step];
        }
    }

    /**
     * The answer of an attempt that committed its work never reached Temporal, which hands out another one.
     *
     * @param list<string> $before
     */
    #[DataProvider('steps')]
    public function testAnotherAttemptOfAStepThatDidItsWorkReturnsTheRecordedResultAndDoesNothing(array $before, string $step): void
    {
        $this->work(...$before);
        $executions = count(TenancyRows::activitiesOf($this->tenant));

        $first = $this->work($step);
        $after = $this->everything();
        $writes = $this->writesToOpenFga();
        $first->repeat();
        $first->runIn(self::getContainer());

        $result = 'create-owner' === $step ? true : (string) $this->tenant;
        self::assertSame([$result, $result], $first->results());
        self::assertSame($after, $this->everything());
        self::assertCount($executions + 1, TenancyRows::activitiesOf($this->tenant));
        self::assertSame($writes, $this->writesToOpenFga(), 'The attempt wrote no tuple again either.');
        self::assertSame([sprintf('The step tenant-provisioning.%s of the workflow test did its work before; attempt 2 returns the recorded result.', $step)], array_values(array_filter(CapturedLog::messages(), static fn(string $message): bool => str_contains($message, 'did its work before'))));
    }

    public function testAStepThatFailedIsNotRecordedSoTheNextAttemptDoesTheWork(): void
    {
        $this->work('create-owner', 'grant-access');
        self::owner()->executeStatement('ALTER TABLE role ADD CONSTRAINT no_default_roles CHECK (default_role IS NULL) NOT VALID');
        $step = $this->work('create-default-roles');
        self::owner()->executeStatement('ALTER TABLE role DROP CONSTRAINT no_default_roles');

        $step->repeat();
        $step->runIn(self::getContainer());

        self::assertSame([StepFailed::class, null], array_map(static fn(?array $failure): ?string => $failure['type'] ?? null, $step->failures()));
        self::assertCount(2, TenancyRows::rolesOf($this->tenant->toRfc4122()));
    }

    public function testAnInputThatIsNoIdFailsWithoutItsValueInTheHistory(): void
    {
        $tasks = new ActivityTasks('identity');
        $tasks->add('tenant-provisioning.activate', 'jo@example.com', $this->founder->toRfc4122(), (string) $this->tenant);
        $tasks->runIn(self::getContainer());

        $failure = $tasks->failures()[0] ?? null;
        self::assertNotNull($failure);
        self::assertSame(StepFailed::class, $failure['type']);
        self::assertStringNotContainsString('jo@example.com', $failure['history']);
    }

    public function testAPermanentFailureOfTheDefaultRolesIsCompensatedToAFailedTenantWithNothingLeft(): void
    {
        self::owner()->executeStatement('ALTER TABLE role ADD CONSTRAINT no_default_roles CHECK (default_role IS NULL) NOT VALID');

        $forward = $this->work('create-owner', 'grant-access', 'create-default-roles');
        self::assertSame([null, null, StepFailed::class], array_map(static fn(?array $failure): ?string => $failure['type'] ?? null, $forward->failures()));
        self::assertSame('tenant-provisioning.create-default-roles failed with Doctrine\DBAL\Exception\DriverException.', $forward->results()[2] ?? null);
        self::assertNotSame([], TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));

        $twice = array_merge(...array_map(static fn(string $step): array => [$step, $step], self::COMPENSATION));
        self::assertSame(array_fill(0, 6, null), $this->work(...$twice)->failures());

        $this->assertNothingLeft();
        self::assertSame([sprintf('The provisioning of tenant %s failed; identity:tenant:provision starts it again.', $this->tenant)], CapturedLog::messages('error'));
        $this->reconcile();
        $this->sync();
        $this->assertNothingLeft();
    }

    public function testTheCompensationTakesBackEveryStep(): void
    {
        $this->work(...array_slice(self::FORWARD, 0, 4), ...self::COMPENSATION);

        $this->assertNothingLeft();
        $changes = array_map(static function (string $payload): string {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            self::assertIsArray($event['data'] ?? null);
            self::assertIsString($event['data']['change'] ?? null);

            return $event['data']['change'];
        }, $this->ofType('audit.permission.changed.v1'));
        self::assertSame(['grant' => 6, 'revoke' => 6], array_count_values($changes), 'The audit log shows each grant and its revocation.');
    }

    public function testAnOpenFgaThatDoesNotAnswerIsTriedAgainAndTheHistoryLearnsNoName(): void
    {
        $this->work('create-owner');
        $this->unreachOpenFga();
        self::ensureKernelShutdown();

        $failed = $this->work('grant-access')->failures()[0] ?? null;

        self::assertNotNull($failed);
        self::assertSame(StepUnavailable::class, $failed['type']);
        self::assertStringNotContainsString('example.com', $failed['history']);
        self::assertStringNotContainsString('jo@', $failed['history']);
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::assertSame(array_fill(0, 4, null), $this->work('grant-access', 'create-default-roles', 'grant-access', 'activate')->failures());
        self::assertSame('active', $this->tenantStatus());
    }

    public function testAFailureOfTheDatabaseLeavesNoValueOfARowInTheHistory(): void
    {
        self::owner()->executeStatement('ALTER TABLE role ADD CONSTRAINT no_default_roles CHECK (default_role IS NULL) NOT VALID');

        $failed = $this->work('create-default-roles')->failures()[0] ?? null;

        self::assertNotNull($failed);
        self::assertStringNotContainsString('administrator', $failed['history']);
        self::assertStringNotContainsString('SQLSTATE', $failed['history']);
    }

    public function testARunThatComesAgainAfterItActivatedTheTenantDoesNothing(): void
    {
        $this->work(...self::FORWARD);
        $events = $this->eventsOfIdentity();

        self::assertSame([false], $this->work('create-owner')->results(), 'The workflow ends after its first step.');
        self::assertSame(array_fill(0, 3, null), $this->work(...self::COMPENSATION)->failures());

        self::assertSame('active', $this->tenantStatus());
        self::assertSame($this->grants(TenancyRows::defaultRolesOf($this->tenant)), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
        self::assertSame($events, $this->eventsOfIdentity());
    }

    public function testALateStepGrantsNothingOnceTheProvisioningFailed(): void
    {
        $this->work('create-owner', ...self::COMPENSATION);

        $late = $this->work('grant-access', 'create-default-roles', 'activate');

        self::assertSame(array_fill(0, 3, StepFailed::class), array_column(array_filter($late->failures()), 'type'));
        $this->assertNothingLeft();
    }

    public function testTheProjectorAndTheReconcileLeaveAPendingTenantToItsProvisioning(): void
    {
        $this->work('create-owner');

        $this->sync();
        $this->reconcile();
        self::assertSame([], TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));

        $this->work('grant-access');
        $granted = TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant);
        self::assertCount(2, $granted);
        $this->sync();
        $this->reconcile();
        self::assertSame($granted, TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
    }

    public function testTheReconcileDeletesATupleOfAFailedTenant(): void
    {
        $this->work('create-owner', ...self::COMPENSATION);
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write([new TupleKey((string) new ObjectReference('organization', $this->organization), 'organization', 'tenant:' . $this->tenant)]);

        $this->reconcile();

        $this->assertNothingLeft();
    }

    public function testAnOperatorProvisionsAFailedTenantAgainUnderAnotherWorkflowId(): void
    {
        $this->work('create-owner', ...self::COMPENSATION);
        [$first] = Provisioning::start(self::getContainer(), $this->tenant);

        self::assertSame([Command::SUCCESS, sprintf("Tenant %s is being provisioned again.\n", $this->tenant)], $this->provision((string) $this->tenant));

        self::assertSame('provisioning', $this->tenantStatus());
        $ids = TenancyRows::workflowsOf($this->tenant);
        self::assertCount(2, $ids);
        self::assertSame('tenant-provisioning/' . $this->tenant, $ids[0]);
        self::assertMatchesRegularExpression(sprintf('#^tenant-provisioning/%s/[0-9A-HJKMNP-TV-Z]{26}$#', $this->tenant), $ids[1]);
        [$second] = Provisioning::start(self::getContainer(), $this->tenant);
        self::assertSame([(string) $this->tenant, $this->founder->toRfc4122()], array_slice($second, 0, 2));
        self::assertNotSame($first[2], $second[2]);
        self::assertSame(sprintf('tenant-provisioning/%s/%s', $this->tenant, $second[2]), $ids[1]);
        $this->work(...self::FORWARD);
        self::assertSame('active', $this->tenantStatus());
        self::assertCount(4, $this->eventsOfIdentity());
    }

    public function testARepeatedStepOfAnEarlierRunTakesNothingFromTheNextOne(): void
    {
        $first = Provisioning::start(self::getContainer(), $this->tenant);
        $this->work('create-owner', ...self::COMPENSATION);
        $this->provision((string) $this->tenant);
        $this->work('create-owner', 'grant-access');
        $granted = TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant);

        self::assertSame(array_fill(0, 3, null), $this->workOf($first, ...self::COMPENSATION)->failures());
        self::assertSame([false], $this->workOf($first, 'create-owner')->results());
        self::assertSame(array_fill(0, 3, StepFailed::class), array_column(array_filter($this->workOf($first, 'grant-access', 'create-default-roles', 'activate')->failures()), 'type'));

        self::assertSame('provisioning', $this->tenantStatus());
        self::assertSame($granted, TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
        self::assertSame(array_fill(0, 3, null), $this->work('create-default-roles', 'grant-access', 'activate')->failures());
        self::assertSame('active', $this->tenantStatus());
    }

    public function testAnOperatorTakesOverATenantWhoseRunIsGone(): void
    {
        $lost = Provisioning::start(self::getContainer(), $this->tenant);
        $this->work('create-owner', 'grant-access');

        self::assertSame([Command::SUCCESS, sprintf("Tenant %s is being provisioned again.\n", $this->tenant)], $this->provision((string) $this->tenant, takeOver: true));
        $changes = TenancyRows::eventsOfService('identity', $this->tenant);
        self::assertStringContainsString('"after":{"provisioningRun":', array_last($changes)['payload'] ?? '', 'The audit log shows the change of the run.');

        self::assertSame(array_fill(0, 3, null), $this->workOf($lost, ...self::COMPENSATION)->failures());
        self::assertSame(array_fill(0, 5, null), $this->work(...self::FORWARD)->failures());
        self::assertSame('active', $this->tenantStatus());
        self::assertSame([StepFailed::class], array_column(array_filter($this->workOf($lost, 'activate')->failures()), 'type'), 'The lost run did not activate the tenant.');
        self::assertSame([Command::FAILURE, sprintf("Tenant %s cannot go from active to provisioning.\n", $this->tenant)], $this->provision((string) $this->tenant, takeOver: true));
    }

    public function testATakeOverAlsoProvisionsATenantWhoseRunFailedMeanwhile(): void
    {
        $this->work('create-owner', ...self::COMPENSATION);

        self::assertSame(Command::SUCCESS, $this->provision((string) $this->tenant, takeOver: true)[0]);

        self::assertSame('provisioning', $this->tenantStatus());
    }

    public function testAnOperatorProvisionsNothingButAFailedTenantAgain(): void
    {
        $unknown = new Ulid();

        self::assertSame([Command::FAILURE, sprintf("Tenant %s cannot go from provisioning to provisioning.\n", $this->tenant)], $this->provision((string) $this->tenant));
        self::assertSame([Command::FAILURE, sprintf("There is no tenant %s.\n", $unknown)], $this->provision((string) $unknown));
        self::assertSame([Command::FAILURE, "The id of a tenant is a ULID.\n"], $this->provision('north-plots'));
        self::assertCount(1, TenancyRows::workflowsOf($this->tenant));
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, mixed> what a step changes: the rows of the tenant, its tuples and every event in the outbox
     */
    private function everything(): array
    {
        return [
            'tenant' => TenancyRows::tenantsOf($this->organization->toRfc4122()),
            'memberships' => TenancyRows::membershipsOf($this->tenant->toRfc4122()),
            'roles' => TenancyRows::rolesOf($this->tenant->toRfc4122()),
            'tuples' => TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant),
            'events' => TenancyRows::eventsOf($this->founder, tenantId: $this->tenant),
        ];
    }

    /**
     * @phpstan-impure
     */
    private function writesToOpenFga(): int
    {
        $client = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $client);

        return count(array_filter($client->requests, static fn(array $request): bool => str_ends_with($request['url'], '/write')));
    }

    private function assertNothingLeft(): void
    {
        self::assertSame('failed', $this->tenantStatus());
        self::assertSame([[], []], [TenancyRows::membershipsOf($this->tenant->toRfc4122()), TenancyRows::rolesOf($this->tenant->toRfc4122())]);
        self::assertSame([], TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->founder->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
        self::assertSame([], $this->eventsOfIdentity(), 'No other service learns of a tenant that was never active.');
    }

    private function createTenant(): void
    {
        $container = self::getContainer();
        ActingPrincipal::is($container, $this->founder);
        $transaction = $container->get(TenantTransaction::class);
        $commands = $container->get(CommandBus::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        $transaction->run(fn() => $commands->dispatch(new CreateTenantCommand(Principal::user($this->founder), $this->organization, $this->tenant, self::NAME)));
        ActingPrincipal::forget($container);
    }

    /**
     * Runs the activities in the worker of the kernel, in the trace of the command that asked for the workflow.
     */
    private function work(string ...$steps): ActivityTasks
    {
        return $this->workOf(Provisioning::start(self::getContainer(), $this->tenant), ...$steps);
    }

    /**
     * Runs the activities of the run that was started so.
     *
     * @param array{array{string, string, string}, string} $start
     */
    private function workOf(array $start, string ...$steps): ActivityTasks
    {
        [$input, $traceparent] = $start;
        $tasks = new ActivityTasks('identity');
        foreach ($steps as $step) {
            $tasks->addInTrace($traceparent, 'tenant-provisioning.' . $step, ...$input);
        }
        $tasks->runIn(self::getContainer());

        return $tasks;
    }

    /**
     * What the projector of identity does with an event of the tenant.
     */
    private function sync(): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $commands = self::getContainer()->get(CommandBus::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        $context->enter($this->tenant);
        try {
            $transaction->run(fn() => $commands->dispatch(new SyncTenantAccessCommand(Principal::service('identity'), $this->tenant)));
        } finally {
            $context->reset();
        }
    }

    private function reconcile(): void
    {
        self::assertSame(Command::SUCCESS, $this->console('identity:authz:reconcile', [])[0]);
    }

    /**
     * @return array{int, string}
     */
    private function provision(string $tenant, bool $takeOver = false): array
    {
        return $this->console('identity:tenant:provision', ['tenant' => $tenant] + ($takeOver ? ['--take-over' => true] : []));
    }

    /**
     * @param array<string, string|true> $arguments
     *
     * @return array{int, string} the exit code and the output
     */
    private function console(string $name, array $arguments): array
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find($name));
        $this->recordedSpans();
        $tester->execute($arguments);

        return [$tester->getStatusCode(), $tester->getDisplay()];
    }

    /**
     * @phpstan-impure
     */
    private function tenantStatus(): ?string
    {
        return TenancyRows::tenantsOf($this->organization->toRfc4122())[0]['status'] ?? null;
    }

    /**
     * @param array<string, string> $roles the default roles by their name
     *
     * @return list<string> the tuples of the tenant, sorted
     */
    private function grants(array $roles): array
    {
        self::assertArrayHasKey('administrator', $roles);
        self::assertArrayHasKey('auditor', $roles);
        $permission = fn(string $role, string $permission): string => sprintf('tenant:%1$s#%2$s@role:%1$s/%3$s#assignee', $this->tenant, $permission, $role);
        $grants = [
            sprintf('tenant:%s#organization@organization:%s', $this->tenant, $this->organization),
            sprintf('tenant:%s#owner@user:%s', $this->tenant, $this->founder->toRfc4122()),
            ...array_map(static fn(string $name): string => $permission($roles['administrator'], $name), ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log']),
            $permission($roles['auditor'], 'can_view_audit_log'),
        ];
        sort($grants);

        return $grants;
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the types of the events of the tenant on identity.events.v1
     */
    private function eventsOfIdentity(): array
    {
        return array_column(TenancyRows::eventsOf($this->founder, 'identity.events.v1', $this->tenant), 'type');
    }

    /**
     * @return list<string> the payloads
     */
    private function ofType(string $type): array
    {
        return array_column(array_filter(TenancyRows::eventsOf($this->founder, tenantId: $this->tenant), static fn(array $event): bool => $type === $event['type']), 'payload');
    }

    private static function owner(): Connection
    {
        $url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }

    private function unreachOpenFga(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = 'http://127.0.0.1:9';
    }

    private function reachOpenFga(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
    }
}

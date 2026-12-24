<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Console;

use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Infrastructure\Console\ReconcileAccessCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\AccessDriftMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemAccessGrants;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredCell;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The reconcile of the authorization tuples of identity against the OpenFGA of the test run and every row of the test
 * database. A first run repairs what the other tests of the run left.
 */
#[CoversClass(ReconcileAccessCommand::class)]
#[CoversClass(SystemAccessGrants::class)]
#[CoversClass(AccessDriftMetrics::class)]
final class ReconcileAccessCommandTest extends KernelTestCase
{
    use RecordsSpans;

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testItWritesAMissingTupleDeletesASurplusOneAndTheDriftShowsBothOnceThenNothing(): void
    {
        $owner = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $tenantObject = 'tenant:' . $tenant;
        $ownerTuple = new TupleKey('user:' . $owner->toRfc4122(), 'owner', $tenantObject);
        $surplus = new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'member', $tenantObject);
        self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
        self::client()->write([$surplus], [$ownerTuple]);
        CapturedLog::clear();

        [$repairing, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $repairing->getStatusCode(), $repairing->getDisplay());
        self::assertSame(sprintf("Repaired %s: wrote 1 and deleted 1 tuple(s).\n", $tenantObject), $repairing->getDisplay());
        self::assertSame(['missing' => 1, 'surplus' => 1], $drift);
        self::assertContains($ownerTuple->toString(), TupleReads::of(self::getContainer(), $tenantObject));
        self::assertNotContains($surplus->toString(), TupleReads::of(self::getContainer(), $tenantObject));
        self::assertSame(['The reconcile wrote 1 missing and deleted 1 surplus authorization tuple(s).'], CapturedLog::messages('warning'));

        [$next, $none] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $next->getStatusCode(), $next->getDisplay());
        self::assertSame("Every authorization tuple of identity is in step with its rows.\n", $next->getDisplay());
        self::assertSame(['missing' => 0, 'surplus' => 0], $none);
    }

    public function testATupleOfAnObjectThatNoRowCanNameIsDeleted(): void
    {
        $this->reconcile();
        $stray = new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'owner', 'tenant:' . strtolower((string) new Ulid()));
        self::client()->write([$stray]);

        [$tester, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['missing' => 0, 'surplus' => 1], $drift);
        self::assertSame([], TupleReads::of(self::getContainer(), $stray->object));
    }

    public function testTheTuplesOfARoleAreMadeWhatItsRowGrants(): void
    {
        $tenant = StoredTenants::create(self::getContainer());
        $custom = StoredTenants::addRole(self::getContainer(), $tenant, 'Volunteers', [RolePermission::ManageMembers, RolePermission::ViewAuditLog]);
        $auditor = StoredTenants::addDefaultRole(self::getContainer(), $tenant, DefaultRole::Auditor);
        self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
        $object = static fn(Ulid $role): string => sprintf('role:%s/%s', $tenant, $role);
        $permission = static fn(Ulid $role, string $relation): string => sprintf('tenant:%s#%s@%s#assignee', $tenant, $relation, $object($role));
        $expected = [
            $permission($custom, 'can_manage_members'),
            $permission($custom, 'can_view_audit_log'),
            $permission($auditor, 'can_view_audit_log'),
        ];
        $granted = static fn(): array => array_values(array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $tenant), static fn(string $tuple): bool => str_contains($tuple, '#can_')));
        self::assertEqualsCanonicalizing($expected, $granted(), 'A tenant and roles stored without their tuples get them.');
        self::assertSame([sprintf('%s#tenant@tenant:%s', $object($custom), $tenant)], TupleReads::of(self::getContainer(), $object($custom)));

        $deleted = new Ulid();
        self::client()->write([
            new TupleKey($object($custom) . '#assignee', 'can_manage_roles', 'tenant:' . $tenant),
            new TupleKey($object($deleted) . '#assignee', 'can_manage_members', 'tenant:' . $tenant),
            new TupleKey('tenant:' . $tenant, 'tenant', $object($deleted)),
            new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'assignee', $object($deleted)),
        ], [
            new TupleKey($object($custom) . '#assignee', 'can_view_audit_log', 'tenant:' . $tenant),
            new TupleKey('tenant:' . $tenant, 'tenant', $object($custom)),
        ]);
        [$repairing, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $repairing->getStatusCode(), $repairing->getDisplay());
        self::assertSame(['missing' => 2, 'surplus' => 4], $drift);
        self::assertEqualsCanonicalizing($expected, $granted());
        self::assertSame([sprintf('%s#tenant@tenant:%s', $object($custom), $tenant)], TupleReads::of(self::getContainer(), $object($custom)));
        self::assertSame([], TupleReads::of(self::getContainer(), $object($deleted)));
        self::assertSame(['missing' => 0, 'surplus' => 0], $this->reconcile()[1]);
    }

    public function testTheAssigneesOfARoleAreMadeWhatItsAssignmentsGrant(): void
    {
        $member = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $member);
        $role = StoredTenants::addRole(self::getContainer(), $tenant, 'Volunteers', []);
        $group = StoredTenants::addGroup(self::getContainer(), $tenant, 'Pruners');
        StoredTenants::assignRole(self::getContainer(), $tenant, $role, $member);
        StoredTenants::assignRole(self::getContainer(), $tenant, $role, $group);
        $object = sprintf('role:%s/%s', $tenant, $role);
        $assignees = [new TupleKey(sprintf('group:%s/%s#member', $tenant, $group), 'assignee', $object), new TupleKey('user:' . $member->toRfc4122(), 'assignee', $object)];
        $expected = [...array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $assignees), sprintf('%s#tenant@tenant:%s', $object, $tenant)];

        self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
        self::assertSame($expected, TupleReads::of(self::getContainer(), $object), 'Assignments stored without their tuples get them.');
        self::assertSame(['missing' => 0, 'surplus' => 0], $this->reconcile()[1], 'The assignees of a role stay.');

        self::client()->write([new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'assignee', $object), new TupleKey(sprintf('group:%s/%s#member', $tenant, new Ulid()), 'assignee', $object)], $assignees);
        self::assertSame(['missing' => 2, 'surplus' => 2], $this->reconcile()[1]);
        self::assertSame($expected, TupleReads::of(self::getContainer(), $object));
    }

    public function testATupleOfARoleThatNamesNoTenantOrNoIdInItsCanonicalFormIsDeleted(): void
    {
        $this->reconcile();
        $user = 'user:' . Uuid::v4()->toRfc4122();
        $strays = array_map(static fn(string $id): TupleKey => new TupleKey($user, 'assignee', 'role:' . $id), [
            (string) new Ulid(),
            sprintf('%s/auditors', new Ulid()),
            sprintf('%s/%s', new Ulid(), strtolower((string) new Ulid())),
            sprintf('%s/%s/%s', new Ulid(), new Ulid(), new Ulid()),
        ]);
        self::client()->write($strays);

        [$tester, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['missing' => 0, 'surplus' => 4], $drift);
        self::assertSame([[], [], [], []], array_map(static fn(TupleKey $stray): array => TupleReads::of(self::getContainer(), $stray->object), $strays));
    }

    public function testTheOperatorOfTheCellIsMadeWhatItsBootstrapGrantsAndThatOfAnotherCellGoes(): void
    {
        $operator = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $operator);
        $cell = StoredCell::redeemedBy(self::getContainer(), $operator);
        $object = 'cell:' . $cell->toRfc4122();
        $tuple = new TupleKey('user:' . $operator->toRfc4122(), 'operator', $object);
        try {
            self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
            self::assertSame([$tuple->toString()], TupleReads::of(self::getContainer(), $object), 'An operator stored without their tuple gets it.');

            $strays = [
                new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'operator', $object),
                new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'operator', 'cell:' . Uuid::v4()->toRfc4122()),
                new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'operator', 'cell:green-valley'),
            ];
            self::client()->write($strays, [$tuple]);
            self::assertSame(['missing' => 1, 'surplus' => 3], $this->reconcile()[1]);
            self::assertSame([$tuple->toString()], TupleReads::of(self::getContainer(), $object));
            self::assertSame([[], []], array_map(static fn(TupleKey $stray): array => TupleReads::of(self::getContainer(), $stray->object), array_slice($strays, 1)));
            self::assertSame(['missing' => 0, 'surplus' => 0], $this->reconcile()[1]);
        } finally {
            StoredCell::remove();
        }
    }

    public function testAnOpenFgaThatDoesNotAnswerFailsTheRunWithAnError(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = 'http://127.0.0.1:9';
        try {
            [$tester] = $this->reconcile();
        } finally {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $apiUrl;
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringStartsWith('The reconcile failed: ', $tester->getDisplay());
        self::assertCount(1, CapturedLog::messages('error'));
        self::assertStringStartsWith('The reconcile of the authorization tuples failed: ', CapturedLog::messages('error')[0]);
    }

    public function testTheTuplesOfAGroupAreMadeWhatItsRowsGrant(): void
    {
        $member = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $member);
        $group = StoredTenants::addGroup(self::getContainer(), $tenant, 'Pruners', $member);
        $object = static fn(Ulid $group): string => sprintf('group:%s/%s', $tenant, $group);
        $granted = [new TupleKey('user:' . $member->toRfc4122(), 'member', $object($group)), new TupleKey('tenant:' . $tenant, 'tenant', $object($group))];
        $expected = array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $granted);
        self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
        self::assertSame($expected, TupleReads::of(self::getContainer(), $object($group)), 'A group stored without its tuples gets them.');
        self::assertSame(['missing' => 0, 'surplus' => 0], $this->reconcile()[1], 'The tuples of a group stay.');

        $deleted = new Ulid();
        $stranger = 'user:' . Uuid::v4()->toRfc4122();
        $strays = array_map(static fn(string $id): TupleKey => new TupleKey($stranger, 'member', 'group:' . $id), [(string) new Ulid(), sprintf('%s/pruners', new Ulid()), sprintf('%s/%s', $tenant, strtolower((string) $group))]);
        self::client()->write([
            new TupleKey($stranger, 'member', $object($group)),
            new TupleKey($stranger, 'member', $object($deleted)),
            new TupleKey('tenant:' . $tenant, 'tenant', $object($deleted)),
            ...$strays,
        ], $granted);
        [$repairing, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $repairing->getStatusCode(), $repairing->getDisplay());
        self::assertSame(['missing' => 2, 'surplus' => 6], $drift);
        self::assertSame($expected, TupleReads::of(self::getContainer(), $object($group)));
        self::assertSame([[], [], [], []], array_map(static fn(string $object): array => TupleReads::of(self::getContainer(), $object), [$object($deleted), ...array_column($strays, 'object')]));
    }

    /**
     * Runs the reconcile in a kernel of its own, with the metrics recorded.
     *
     * @phpstan-impure
     *
     * @return array{CommandTester, array<string, float|int>} the run and its drift by kind
     */
    private function reconcile(): array
    {
        self::ensureKernelShutdown();
        $metrics = RecordedMetrics::start();
        try {
            $tester = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
            $tester->execute([]);
            $drift = [];
            foreach ($metrics->points(AccessDriftMetrics::DRIFT) as $point) {
                $kind = $point['attributes']['kind'] ?? null;
                self::assertIsString($kind);
                $drift[$kind] = $point['value'];
            }
        } finally {
            $metrics->stop();
        }
        ksort($drift);

        return [$tester, $drift];
    }

    private static function client(): OpenFgaClient
    {
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);

        return $client;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Console;

use GardenManager\Identity\Tenancy\Infrastructure\Console\ReconcileAccessCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\AccessDriftMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemAccessGrants;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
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

    /**
     * Runs the reconcile in a kernel of its own, with the metrics recorded.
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

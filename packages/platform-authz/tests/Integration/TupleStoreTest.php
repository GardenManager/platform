<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use Closure;
use GardenManager\Platform\Authz\Checker\CheckMemo;
use GardenManager\Platform\Authz\Checker\ConsistencyPolicy;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Tests\Fixture\InMemoryPrincipalActivity;
use GardenManager\Platform\Authz\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\TenantContext;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * The tuples of a store of its own through TupleStore: writes beyond the limit of one Write, reads of every page, the
 * order of deletes and writes, and the principals whose checks read the datastore afterwards.
 */
#[CoversClass(TupleStore::class)]
final class TupleStoreTest extends TestCase
{
    private OpenFgaSettings $settings;
    private InMemoryPrincipalActivity $activity;
    private TupleStore $store;

    protected function setUp(): void
    {
        $this->settings = TestOpenFga::stores()->create('platform-authz-tuple-store', TestOpenFga::model());
        $client = TestOpenFga::client($this->settings);
        $this->activity = new InMemoryPrincipalActivity();
        $this->store = $this->store(static fn(): OpenFgaClient => $client);
    }

    protected function tearDown(): void
    {
        TestOpenFga::stores()->delete($this->settings);
    }

    public function testMoreTuplesThanOneWriteTakesAreWrittenInChunksAndReadBackPageByPage(): void
    {
        $tuples = array_map(static fn(int $user): TupleKey => new TupleKey('user:u' . $user, 'member', 'tenant:t1'), range(1, OpenFgaClient::MAX_TUPLES_PER_WRITE + 50));

        $this->store->write($tuples);

        self::assertCount(150, $this->store->ofObject('tenant:t1'));
        self::assertSame([100, 50], array_map(count(...), iterator_to_array($this->store->all(), false)));

        $this->store->write([], $tuples);

        self::assertSame([], $this->store->ofObject('tenant:t1'));
    }

    public function testTheTuplesOfAnObjectAreReadByTheirRelationOrTheirUser(): void
    {
        $alice = new TupleKey('user:alice', 'member', 'tenant:t1');
        $bob = new TupleKey('user:bob', 'member', 'tenant:t1');
        $organization = new TupleKey('organization:o1', 'organization', 'tenant:t1');
        $this->store->write([$alice, $bob, $organization, new TupleKey('user:alice', 'member', 'tenant:t2')]);

        self::assertEqualsCanonicalizing([$alice, $bob], $this->store->ofObject('tenant:t1', 'member'));
        self::assertEquals([$alice], $this->store->ofObject('tenant:t1', user: 'user:alice'));
        self::assertEquals([$bob], $this->store->ofObject('tenant:t1', 'member', 'user:bob'));
        self::assertSame([], $this->store->ofObject('tenant:t1', 'organization', 'user:bob'));
    }

    public function testTheDeletesGoBeforeTheWrites(): void
    {
        $tuple = new TupleKey('user:alice', 'member', 'tenant:t1');
        $this->store->write([$tuple]);

        $this->store->write([$tuple], [$tuple, new TupleKey('user:bob', 'member', 'tenant:t1')]);

        self::assertEquals([$tuple], $this->store->ofObject('tenant:t1'));
    }

    public function testTheUsersAndServicesThatTheTuplesNameCheckWithHigherConsistencyAfterwards(): void
    {
        $user = Principal::user(Uuid::v4());
        $other = Principal::user(Uuid::v4());

        $this->store->write([new TupleKey((string) $user, 'member', 'tenant:t1')], [new TupleKey('service:audit', 'member', 'tenant:t2'), new TupleKey('user:not-a-uuid', 'member', 'tenant:t3')]);

        self::assertNotNull($this->activity->read($user)->writtenUntil);
        self::assertNotNull($this->activity->read(Principal::service('audit'))->writtenUntil);
        self::assertNull($this->activity->read($other)->writtenUntil);
    }

    public function testAClientWithoutSettingsIsUnavailable(): void
    {
        $store = $this->store(static fn(): never => throw new InvalidArgumentException('OPENFGA_STORE_ID is no ULID.'));

        $this->expectException(OpenFgaUnavailable::class);
        $this->expectExceptionMessageIsOrContains('The OpenFGA Write has no settings: OPENFGA_STORE_ID is no ULID.');

        $store->write([new TupleKey('user:alice', 'member', 'tenant:t1')]);
    }

    /**
     * @param Closure(): OpenFgaClient $client
     */
    private function store(Closure $client): TupleStore
    {
        $policy = new ConsistencyPolicy($this->activity, new TenantContext(), new MockClock(), new RecordingLogger());

        return new TupleStore($client, new RecentAuthorizationWrites($policy, new CheckMemo()));
    }
}

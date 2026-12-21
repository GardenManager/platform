<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Checker;

use GardenManager\Platform\Authz\Checker\ConsistencyPolicy;
use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\Tests\Fixture\InMemoryPrincipalActivity;
use GardenManager\Platform\Authz\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ConsistencyPolicy::class)]
final class ConsistencyPolicyTest extends TestCase
{
    private InMemoryPrincipalActivity $activity;
    private TenantContext $tenants;
    private MockClock $clock;
    private RecordingLogger $logger;
    private ConsistencyPolicy $policy;
    private Principal $alice;

    protected function setUp(): void
    {
        $this->activity = new InMemoryPrincipalActivity();
        $this->tenants = new TenantContext();
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->logger = new RecordingLogger();
        $this->policy = new ConsistencyPolicy($this->activity, $this->tenants, $this->clock, $this->logger);
        $this->alice = Principal::user(Uuid::v4());
    }

    public function testAnAccessChangeReadsTheDatastoreWithoutReadingTheActivity(): void
    {
        self::assertSame(Consistency::HigherConsistency, $this->policy->consistency($this->alice, $this->organization(), true));
        self::assertSame(0, $this->activity->reads);
    }

    public function testTheFirstCheckInATenantAfterAnotherReadsTheDatastore(): void
    {
        $north = new Ulid();
        $south = new Ulid();

        self::assertSame(Consistency::HigherConsistency, $this->check($north));
        self::assertSame(Consistency::MinimizeLatency, $this->check($north), 'within the request');
        $this->policy->reset();
        self::assertSame(Consistency::MinimizeLatency, $this->check($north), 'in the next request');
        self::assertSame(Consistency::HigherConsistency, $this->check($south), 'in another tenant');
        $this->policy->reset();
        self::assertSame(Consistency::HigherConsistency, $this->check($north), 'back in the first tenant');
    }

    public function testTheTenantOfTheRequestCountsForAnObjectOfAnotherType(): void
    {
        $tenant = new Ulid();
        $this->tenants->enter($tenant);

        self::assertSame(Consistency::HigherConsistency, $this->policy->consistency($this->alice, $this->organization(), false));
        $this->policy->answered($this->alice, $this->organization());
        $this->policy->reset();
        self::assertSame(Consistency::MinimizeLatency, $this->policy->consistency($this->alice, new ObjectReference('tenant', $tenant), false));
    }

    public function testACheckOutsideEveryTenantKeepsTheDefault(): void
    {
        self::assertSame(Consistency::MinimizeLatency, $this->policy->consistency($this->alice, $this->organization(), false));
    }

    public function testTheChecksOfAPrincipalReadTheDatastoreForTheWindowAfterItsOwnWrite(): void
    {
        $tenant = new Ulid();
        $this->check($tenant);

        $this->policy->written($this->alice);
        self::assertSame(Consistency::HigherConsistency, $this->check($tenant));
        $this->policy->reset();
        $this->clock->sleep(ConsistencyPolicy::OWN_WRITE_WINDOW - 0.5);
        self::assertSame(Consistency::HigherConsistency, $this->check($tenant), 'in another request within the window');
        $this->policy->reset();
        $this->clock->sleep(1);
        self::assertSame(Consistency::MinimizeLatency, $this->check($tenant), 'after the window');
        self::assertSame(Consistency::MinimizeLatency, $this->policy->consistency(Principal::service('audit'), $this->organization(), false), 'for another principal');
    }

    public function testWithoutItsActivityEveryCheckReadsTheDatastoreAndOneWarningIsLogged(): void
    {
        $this->activity->unavailable = true;

        self::assertSame(Consistency::HigherConsistency, $this->policy->consistency($this->alice, $this->organization(), false));
        self::assertSame(Consistency::HigherConsistency, $this->policy->consistency($this->alice, $this->organization(), false));
        $this->policy->answered($this->alice, new ObjectReference('tenant', new Ulid()));

        self::assertSame(['The checks of {principal} ask for higher consistency: {reason}'], $this->logger->messages(LogLevel::WARNING));
    }

    public function testAWriteThatCannotBeRecordedKeepsTheRequestOnHigherConsistency(): void
    {
        $tenant = new Ulid();
        $this->check($tenant);
        $this->activity->unavailable = true;

        $this->policy->written($this->alice);

        self::assertSame(Consistency::HigherConsistency, $this->policy->consistency($this->alice, new ObjectReference('tenant', $tenant), false));
        self::assertCount(1, $this->logger->messages(LogLevel::WARNING));
    }

    /**
     * @phpstan-impure
     */
    private function check(Ulid $tenant): Consistency
    {
        $object = new ObjectReference('tenant', $tenant);
        $consistency = $this->policy->consistency($this->alice, $object, false);
        $this->policy->answered($this->alice, $object);

        return $consistency;
    }

    private function organization(): ObjectReference
    {
        return new ObjectReference('organization', new Ulid());
    }
}

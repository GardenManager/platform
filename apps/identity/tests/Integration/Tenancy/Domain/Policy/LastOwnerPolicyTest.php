<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The removal of a membership through the probe of the test environment, in which its principal leaves the tenant of
 * the URL, against the test database and the OpenFGA of the test run.
 */
#[CoversClass(LastOwnerPolicy::class)]
#[CoversClass(MembershipRemoval::class)]
final class LastOwnerPolicyTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        $this->owner = AuthorizationTuples::principalOf($this->token);
    }

    public function testRemovingTheOnlyOwnerIsAConflictProblemAndChangesNothing(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);

        $problem = self::call($this->client, 'POST', self::leave($tenant), $this->token);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['tenant-last-owner', 'Last owner of the tenant'], [$problem['type'] ?? null, $problem['title'] ?? null]);
        self::assertSame([['user_id' => $this->owner->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $this->owner->toRfc4122(), 'owner', 'tenant:' . $tenant));
        self::assertSame([], TenancyRows::eventsOf($this->owner));
    }

    public function testAnOwnerLeavesWhileAnotherOwnerRemainsAndTheGateRefusesTheirNextRequest(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
        $other = Uuid::v4();
        StoredTenants::addOwner(self::getContainer(), $tenant, $other);

        self::call($this->client, 'POST', self::leave($tenant), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([['user_id' => $other->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->owner->toRfc4122(), 'owner', 'tenant:' . $tenant));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $other->toRfc4122(), 'owner', 'tenant:' . $tenant));
        self::assertSame(['audit.data.changed.v1', 'audit.permission.changed.v1'], array_column(TenancyRows::eventsOf($this->owner), 'type'), 'The deletion of the membership and the revocation of its permission.');
        $problem = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $tenant), $this->token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
    }

    public function testAUserWithoutAMembershipIsANotFoundProblem(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        $organization = new Ulid();
        AuthorizationTuples::tenantOf(self::getContainer(), $tenant, $organization);
        AuthorizationTuples::organizationAdmin(self::getContainer(), $organization, $this->owner);

        $problem = self::call($this->client, 'POST', self::leave($tenant), $this->token);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('membership-not-found', $problem['type'] ?? null);
        self::assertCount(1, TenancyRows::membershipsOf($tenant->toRfc4122()));
    }

    private static function leave(Ulid $tenant): string
    {
        return sprintf('/v1/tenants/%s/tenancy-probe/leave', $tenant);
    }
}

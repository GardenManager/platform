<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Query\ListMyTenantsQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MyTenantsProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MyTenantsResource;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineTenantRepository;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/me/tenants, with access tokens of the stub provider: Alice creates two tenants of her organization, Bob
 * signs up to one of his own. Alice's tenants are of her memberships and of the organization she administers.
 */
#[CoversClass(MyTenantsProvider::class)]
#[CoversClass(ListMyTenantsQueryHandler::class)]
#[CoversClass(DoctrineTenantRepository::class)]
#[CoversClass(IdCursor::class)]
final class MyTenantsApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private KernelBrowser $client;
    private string $organization;
    private string $alice;
    private string $bob;
    /**
     * @var list<array{id: string, name: string, status: string, access: string}>
     */
    private array $ofAlice = [];
    /**
     * @var array{id: string, name: string, status: string, access: string}
     */
    private array $ofBob;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->alice = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alice Example', 'email' => 'alice@example.com', 'email_verified' => true]);
        $this->bob = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Bob Example', 'email' => 'bob@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->alice);
        self::startSession($this->client, $this->bob);

        $organization = self::createOrganization($this->client, $this->alice);
        self::assertIsString($organization['id'] ?? null);
        $this->organization = $organization['id'];
        foreach (['North plots', 'South plots'] as $name) {
            $tenant = self::createTenant($this->client, $this->alice, $organization['id'], ['name' => $name]);
            self::assertIsString($tenant['id'] ?? null);
            $this->ofAlice[] = ['id' => $tenant['id'], 'name' => $name, 'status' => 'active', 'access' => 'member'];
        }
        $personal = self::signUp($this->client, $this->bob);
        self::assertSame('Bob Example', $personal['name'] ?? null);
        $ofBob = self::page($this->client, $this->bob)['items'];
        self::assertCount(1, $ofBob);
        $this->ofBob = $ofBob[0];
    }

    public function testEachUserGetsOnlyTheirOwnTenantsWithIdNameAndStatus(): void
    {
        self::assertSame(['items' => $this->ofAlice, 'next' => null, 'previous' => null], self::page($this->client, $this->alice));
        self::assertSame(['Bob Example', 'active', 'member'], [$this->ofBob['name'], $this->ofBob['status'], $this->ofBob['access']]);
        self::assertNotContains($this->ofBob['id'], array_column($this->ofAlice, 'id'));
    }

    public function testAnAdminOfAnOrganizationGetsItsTenantsWithoutAMembershipBesideTheirOwnInTheOrderOfTheirIds(): void
    {
        self::call($this->client, 'PUT', $this->adminOfTheOrganization($this->bob), $this->alice);
        self::assertResponseStatusCodeSame(204);

        $expected = [$this->ofBob, ...array_map(static fn(array $tenant): array => array_replace($tenant, ['access' => 'organization-admin']), $this->ofAlice)];
        usort($expected, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        self::assertSame(['items' => $expected, 'next' => null, 'previous' => null], self::page($this->client, $this->bob));
        self::assertSame($this->ofAlice, self::page($this->client, $this->alice)['items']);
    }

    public function testTheFounderGetsAPendingTenantAsAnAdminOfItsOrganization(): void
    {
        $pending = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $this->organization), $this->alice, ['name' => 'Hill plots']);
        self::assertResponseStatusCodeSame(201);

        self::assertSame([...$this->ofAlice, ['id' => $pending['id'] ?? null, 'name' => 'Hill plots', 'status' => 'provisioning', 'access' => 'organization-admin']], self::page($this->client, $this->alice)['items']);
    }

    public function testARevokedAdminOfAnOrganizationGetsItsTenantsNoMore(): void
    {
        self::call($this->client, 'PUT', $this->adminOfTheOrganization($this->bob), $this->alice);
        self::assertResponseStatusCodeSame(204);
        self::call($this->client, 'DELETE', $this->adminOfTheOrganization($this->bob), $this->alice);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([$this->ofBob], self::page($this->client, $this->bob)['items']);
    }

    public function testAMemberOfATenantGetsOnlyTheTenantsOfTheirMemberships(): void
    {
        $carol = Uuid::v4()->toRfc4122();
        $north = $this->ofAlice[0] ?? self::fail('Alice has no tenant.');
        StoredTenants::addMember(self::getContainer(), Ulid::fromString($north['id']), self::principalIdOf($carol));

        self::assertSame([$north], self::page($this->client, StubOidcProvider::accessToken($carol, []))['items']);
    }

    public function testTheAnswerIsPlainJson(): void
    {
        self::call($this->client, 'GET', '/v1/me/tenants', $this->alice);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['items', 'next', 'previous'], array_keys(self::body($this->client)));
    }

    public function testAUserWithoutMembershipsGetsAnEmptyPage(): void
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'carol@example.com']);

        self::assertSame(['items' => [], 'next' => null, 'previous' => null], self::page($this->client, $token));
    }

    public function testATenantIsListedInItsStatus(): void
    {
        $dana = Uuid::v4()->toRfc4122();
        $suspended = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, self::principalIdOf($dana), 'Closed plots');

        self::assertSame(
            [['id' => (string) $suspended, 'name' => 'Closed plots', 'status' => 'suspended', 'access' => 'member']],
            self::page($this->client, StubOidcProvider::accessToken($dana, []))['items'],
        );
    }

    public function testTheCursorsOfAPageLeadToTheNextAndBackToThePrevious(): void
    {
        $erin = Uuid::v4()->toRfc4122();
        $stored = [];
        foreach (range(1, ListMyTenantsQueryHandler::PAGE_SIZE + 1) as $number) {
            $stored[] = (string) StoredTenants::create(self::getContainer(), owner: self::principalIdOf($erin), name: sprintf('Plot %02d', $number));
        }
        $token = StubOidcProvider::accessToken($erin, []);

        $first = self::page($this->client, $token);
        self::assertIsString($first['next']);
        $second = self::page($this->client, $token, $first['next']);
        self::assertIsString($second['previous']);
        $back = self::page($this->client, $token, $second['previous']);

        self::assertSame(array_slice($stored, 0, ListMyTenantsQueryHandler::PAGE_SIZE), array_column($first['items'], 'id'));
        self::assertNull($first['previous']);
        self::assertSame([array_last($stored)], array_column($second['items'], 'id'));
        self::assertNull($second['next']);
        self::assertSame($first, $back);
    }

    public function testTheCursorsRunOverTheTenantsOfMembershipsAndOfAdministeredOrganizationsAlike(): void
    {
        $fern = Uuid::v4()->toRfc4122();
        $principal = self::principalIdOf($fern);
        $parks = StoredTenants::organization(self::getContainer(), $principal);
        $stored = [];
        foreach (range(1, ListMyTenantsQueryHandler::PAGE_SIZE + 1) as $number) {
            $tenant = 0 === $number % 2
                ? StoredTenants::create(self::getContainer(), owner: $principal, name: sprintf('Plot %02d', $number))
                : StoredTenants::create(self::getContainer(), name: sprintf('Park %02d', $number), organizationId: $parks);
            $stored[(string) $tenant] = 0 === $number % 2 ? 'member' : 'organization-admin';
        }
        ksort($stored);
        $token = StubOidcProvider::accessToken($fern, []);

        $first = self::page($this->client, $token);
        self::assertIsString($first['next']);
        $second = self::page($this->client, $token, $first['next']);
        self::assertIsString($second['previous']);
        $back = self::page($this->client, $token, $second['previous']);

        self::assertSame(array_slice($stored, 0, ListMyTenantsQueryHandler::PAGE_SIZE), array_column($first['items'], 'access', 'id'));
        self::assertNull($first['previous']);
        self::assertSame(array_slice($stored, ListMyTenantsQueryHandler::PAGE_SIZE), array_column($second['items'], 'access', 'id'));
        self::assertNull($second['next']);
        self::assertSame($first, $back);
    }

    #[TestWith(['garbage!'])]
    #[TestWith(['YTAxSkFCQw'])]
    #[TestWith(['eDAxS0NGOFk2SzJWNE45UjdUNVczWDFaMEFC'])]
    #[TestWith(['YTAxa2NmOHk2azJ2NG45cjd0NXczeDF6MGFi'])]
    public function testACursorThatNoPageGaveIsABadRequestProblem(string $cursor): void
    {
        $problem = self::call($this->client, 'GET', '/v1/me/tenants?' . http_build_query(['cursor' => $cursor]), $this->alice);

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['cursor-invalid', 'Invalid cursor'], [$problem['type'] ?? null, $problem['title'] ?? null]);
    }

    public function testACursorOfAnotherListIsTheSharedCursorInvalidProblem(): void
    {
        $auditEntryCursor = OpaqueCursor::encode('a1765794615.' . new Ulid());
        $problem = self::call($this->client, 'GET', '/v1/me/tenants?' . http_build_query(['cursor' => $auditEntryCursor]), $this->alice);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['type' => 'cursor-invalid', 'title' => 'Invalid cursor', 'status' => 400, 'detail' => 'The cursor is not one that this list gave; start again from the first page.'], $problem);
    }

    public function testACursorOfAnotherUsersTenantShowsNothingOfTheirs(): void
    {
        $page = self::page($this->client, $this->alice, IdCursor::before(MyTenantsResource::LIST, new Ulid()));

        self::assertSame(array_column($this->ofAlice, 'id'), array_column($page['items'], 'id'));
        self::assertNotContains($this->ofBob['id'], array_column(self::page($this->client, $this->alice, IdCursor::after(MyTenantsResource::LIST, Ulid::fromString($this->ofBob['id'])))['items'], 'id'));
    }

    public function testWithoutATokenItIsUnauthenticated(): void
    {
        self::assertSame('unauthenticated', self::call($this->client, 'GET', '/v1/me/tenants')['type'] ?? null);
        self::assertResponseStatusCodeSame(401);
    }

    private function adminOfTheOrganization(string $token): string
    {
        return sprintf('/v1/organizations/%s/admins/%s', $this->organization, AuthorizationTuples::principalOf($token)->toRfc4122());
    }

    /**
     * @return array{items: list<array{id: string, name: string, status: string, access: string}>, next: ?string, previous: ?string}
     */
    private static function page(KernelBrowser $client, string $token, ?string $cursor = null): array
    {
        $page = self::call($client, 'GET', '/v1/me/tenants' . (null === $cursor ? '' : '?' . http_build_query(['cursor' => $cursor])), $token);
        self::assertResponseStatusCodeSame(200);

        /** @var array{items: list<array{id: string, name: string, status: string, access: string}>, next: ?string, previous: ?string} */
        return $page;
    }
}

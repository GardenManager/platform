<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Query\ListMyTenantsQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MyTenantsProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\TenantCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineTenantRepository;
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
 * signs up to one of his own.
 */
#[CoversClass(MyTenantsProvider::class)]
#[CoversClass(ListMyTenantsQueryHandler::class)]
#[CoversClass(DoctrineTenantRepository::class)]
#[CoversClass(TenantCursor::class)]
final class MyTenantsApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private KernelBrowser $client;
    private string $alice;
    private string $bob;
    /**
     * @var list<array{id: string, name: string, status: string}>
     */
    private array $ofAlice = [];
    /**
     * @var array{id: string, name: string, status: string}
     */
    private array $ofBob;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->alice = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alice Example', 'email' => 'alice@example.com', 'email_verified' => true]);
        $this->bob = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Bob Example', 'email' => 'bob@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->alice);
        self::startSession($this->client, $this->bob);

        $organization = self::call($this->client, 'POST', '/v1/organizations', $this->alice, ['name' => 'Riverside Allotments']);
        self::assertIsString($organization['id'] ?? null);
        foreach (['North plots', 'South plots'] as $name) {
            $tenant = self::call($this->client, 'POST', sprintf('/v1/organizations/%s/tenants', $organization['id']), $this->alice, ['name' => $name]);
            self::assertIsString($tenant['id'] ?? null);
            $this->ofAlice[] = ['id' => $tenant['id'], 'name' => $name, 'status' => 'active'];
        }
        $personal = self::call($this->client, 'POST', '/v1/me/sign-up', $this->bob);
        self::assertSame('Bob Example', $personal['name'] ?? null);
        $ofBob = self::page($this->client, $this->bob)['items'];
        self::assertCount(1, $ofBob);
        $this->ofBob = $ofBob[0];
    }

    public function testEachUserGetsOnlyTheirOwnTenantsWithIdNameAndStatus(): void
    {
        self::assertSame(['items' => $this->ofAlice, 'next' => null, 'previous' => null], self::page($this->client, $this->alice));
        self::assertSame(['Bob Example', 'active'], [$this->ofBob['name'], $this->ofBob['status']]);
        self::assertNotContains($this->ofBob['id'], array_column($this->ofAlice, 'id'));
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
            [['id' => (string) $suspended, 'name' => 'Closed plots', 'status' => 'suspended']],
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
        $page = self::page($this->client, $this->alice, TenantCursor::before(new Ulid()));

        self::assertSame(array_column($this->ofAlice, 'id'), array_column($page['items'], 'id'));
        self::assertNotContains($this->ofBob['id'], array_column(self::page($this->client, $this->alice, TenantCursor::after(Ulid::fromString($this->ofBob['id'])))['items'], 'id'));
    }

    public function testWithoutATokenItIsUnauthenticated(): void
    {
        self::assertSame('unauthenticated', self::call($this->client, 'GET', '/v1/me/tenants')['type'] ?? null);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return array{items: list<array{id: string, name: string, status: string}>, next: ?string, previous: ?string}
     */
    private static function page(KernelBrowser $client, string $token, ?string $cursor = null): array
    {
        $page = self::call($client, 'GET', '/v1/me/tenants' . (null === $cursor ? '' : '?' . http_build_query(['cursor' => $cursor])), $token);
        self::assertResponseStatusCodeSame(200);

        /** @var array{items: list<array{id: string, name: string, status: string}>, next: ?string, previous: ?string} */
        return $page;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use GardenManager\Web\Tenancy\Application\View\MyTenants;
use GardenManager\Web\Tenancy\Application\View\TenantDetails;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\UserTenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Ulid;

#[CoversClass(HttpTenancyApi::class)]
#[CoversClass(UserTenants::class)]
#[CoversClass(MyTenant::class)]
#[CoversClass(MyTenants::class)]
#[CoversClass(TenantDetails::class)]
final class HttpTenancyApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/identity/';
    private const string NORTH = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string SOUTH = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';

    public function testReadsThePagesOfTheTenantsAndTheFirstPageOncePerRequest(): void
    {
        $calls = [];
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url) use (&$calls): JsonMockResponse {
            $calls[] = $method . ' ' . $url;

            return str_contains($url, 'cursor=')
                ? new JsonMockResponse(['items' => [['id' => self::SOUTH, 'name' => 'South plots', 'status' => 'suspended', 'access' => 'organization-admin']], 'next' => null, 'previous' => 'b0'])
                : new JsonMockResponse(['items' => [['id' => self::NORTH, 'name' => 'North plots', 'status' => 'active', 'access' => 'member']], 'next' => 'a1', 'previous' => null]);
        }, self::BASE_URI));

        $first = $api->myTenants();
        self::assertEquals(new MyTenants([new MyTenant(Ulid::fromString(self::NORTH), 'North plots', 'active', 'member')], 'a1'), $first);
        $north = $first->items[0] ?? self::fail('no tenant');
        self::assertTrue($north->isActive());
        self::assertFalse($north->isAdministered());
        self::assertSame($first, $api->myTenants());
        $second = $api->myTenants('a1');
        $south = $second->items[0] ?? self::fail('no tenant');
        self::assertFalse($south->isActive());
        self::assertTrue($south->isAdministered());
        self::assertSame('b0', $second->previous);
        $api->reset();
        $api->myTenants();

        self::assertSame(['GET ' . self::BASE_URI . 'v1/me/tenants', 'GET ' . self::BASE_URI . 'v1/me/tenants?cursor=a1', 'GET ' . self::BASE_URI . 'v1/me/tenants'], $calls);
    }

    public function testReportsTheTenantThatTheUserEntered(): void
    {
        $calls = [];
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = $method . ' ' . $url;

            return new MockResponse('', ['http_code' => 204]);
        }, self::BASE_URI));

        $api->enterTenant(Ulid::fromString(self::NORTH));

        self::assertSame(['POST ' . self::BASE_URI . 'v1/tenants/' . self::NORTH . '/me/session'], $calls);
    }

    public function testEveryCallThatChangesTheTenantsReadsTheFirstPageAgain(): void
    {
        $calls = [];
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url) use (&$calls): JsonMockResponse {
            $calls[] = $method;

            return 'GET' === $method
                ? new JsonMockResponse(['items' => [], 'next' => null, 'previous' => null])
                : new JsonMockResponse(['id' => self::NORTH], ['http_code' => 'PATCH' === $method ? 200 : 201]);
        }, self::BASE_URI));

        $api->myTenants();
        $api->signUp();
        $api->myTenants();
        $api->createTenant(Ulid::fromString(self::SOUTH), 'North plots', '');
        $api->myTenants();
        $api->renameTenant(Ulid::fromString(self::NORTH), '"1"', 'North allotments');
        $api->myTenants();
        $api->createOrganization('Riverside', 'key-1');
        $api->myTenants();

        self::assertSame(['GET', 'POST', 'GET', 'POST', 'GET', 'PATCH', 'GET', 'POST'], $calls);
    }

    public function testACreationSendsItsNameAndItsIdempotencyKeyAndReturnsTheNewId(): void
    {
        $requests = [];
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): JsonMockResponse {
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $requests[] = [$method, $url, $options['body'] ?? null, $headers['idempotency-key'] ?? []];

            return new JsonMockResponse(['id' => self::NORTH, 'name' => 'Riverside'], ['http_code' => 201]);
        }, self::BASE_URI));

        self::assertTrue(Ulid::fromString(self::NORTH)->equals($api->createOrganization('Riverside', 'key-1')));
        self::assertTrue(Ulid::fromString(self::NORTH)->equals($api->createTenant(Ulid::fromString(self::SOUTH), 'North plots', 'key-2')));

        self::assertSame([
            ['POST', self::BASE_URI . 'v1/organizations', '{"name":"Riverside"}', ['Idempotency-Key: key-1']],
            ['POST', self::BASE_URI . 'v1/organizations/' . self::SOUTH . '/tenants', '{"name":"North plots"}', ['Idempotency-Key: key-2']],
        ], $requests);
    }

    public function testReadsATenantWithItsEtagWhichARenameSendsBack(): void
    {
        $requests = [];
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): JsonMockResponse {
            $headers = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $requests[] = [$method, $url, $options['body'] ?? null, $headers['if-match'] ?? []];

            return new JsonMockResponse(['id' => self::NORTH, 'organizationId' => self::SOUTH, 'name' => 'North plots'], ['response_headers' => ['ETag' => '"3"']]);
        }, self::BASE_URI));

        $tenant = $api->tenant(Ulid::fromString(self::NORTH));
        self::assertEquals(new TenantDetails('North plots', '"3"', Ulid::fromString(self::SOUTH)), $tenant);
        $api->renameTenant(Ulid::fromString(self::NORTH), $tenant->etag, 'North allotments');

        self::assertSame(['PATCH', self::BASE_URI . 'v1/tenants/' . self::NORTH, '{"name":"North allotments"}', ['If-Match: "3"']], $requests[1] ?? null);
    }

    public function testDeletesATenantOfAnOrganizationWithItsName(): void
    {
        $response = new JsonMockResponse([], ['http_code' => 202]);
        $api = new HttpTenancyApi(new MockHttpClient($response, self::BASE_URI));

        $api->deleteTenant(Ulid::fromString(self::SOUTH), Ulid::fromString(self::NORTH), 'North plots');

        self::assertSame('PUT', $response->getRequestMethod());
        self::assertSame(self::BASE_URI . 'v1/organizations/' . self::SOUTH . '/tenants/' . self::NORTH . '/deletion', $response->getRequestUrl());
        self::assertSame('{"name":"North plots"}', $response->getRequestOptions()['body'] ?? null);
    }

    /**
     * @param array<string, string> $members
     */
    #[TestWith([['organizationId' => self::SOUTH]])]
    #[TestWith([['name' => 'North plots']])]
    #[TestWith([['name' => 'North plots', 'organizationId' => 'south']])]
    public function testATenantWithoutANameOrAnOrganizationIsATransportFailure(array $members): void
    {
        $api = new HttpTenancyApi(new MockHttpClient(new JsonMockResponse(['id' => self::NORTH] + $members, ['response_headers' => ['ETag' => '"3"']]), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);

        $api->tenant(Ulid::fromString(self::NORTH));
    }

    public function testACreationWithoutTheIdOfWhatItCreatedIsATransportFailure(): void
    {
        $api = new HttpTenancyApi(new MockHttpClient(new JsonMockResponse(['id' => 'riverside'], ['http_code' => 201]), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);
        $this->expectExceptionMessageIsOrContains('POST v1/organizations answered 201 without the id of what it created.');

        $api->createOrganization('Riverside', '');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function itemsThatAreNoTenant(): iterable
    {
        yield 'without an id' => [['name' => 'North plots', 'status' => 'active', 'access' => 'member']];
        yield 'with an id that is no ULID' => [['id' => 'north', 'name' => 'North plots', 'status' => 'active', 'access' => 'member']];
        yield 'with a name that is not text' => [['id' => self::NORTH, 'name' => 7, 'status' => 'active', 'access' => 'member']];
        yield 'without a status' => [['id' => self::NORTH, 'name' => 'North plots', 'access' => 'member']];
        yield 'without an access' => [['id' => self::NORTH, 'name' => 'North plots', 'status' => 'active']];
    }

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('itemsThatAreNoTenant')]
    public function testAnItemThatIsNoTenantIsATransportFailure(array $item): void
    {
        $api = new HttpTenancyApi(new MockHttpClient(new JsonMockResponse(['items' => [$item], 'next' => null, 'previous' => null]), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);
        $this->expectExceptionMessageIsOrContains('GET v1/me/tenants answered 200 with a tenant that is not {id, name, status, access}.');

        $api->myTenants();
    }

    public function testFindsATenantOnALaterPageAndGivesUpAfterTheLastOrTheMaximumPage(): void
    {
        $pages = new \ArrayObject();
        $api = new HttpTenancyApi(new MockHttpClient(static function (string $method, string $url) use ($pages): JsonMockResponse {
            $pages->append($url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $index = (int) ($query['cursor'] ?? 0);

            return new JsonMockResponse([
                'items' => [['id' => 2 === $index ? self::SOUTH : (string) new Ulid(), 'name' => 'Plot ' . $index, 'status' => 'active', 'access' => 'member']],
                'next' => (string) ($index + 1),
                'previous' => null,
            ]);
        }, self::BASE_URI));
        $tenants = new UserTenants($api);

        self::assertSame('Plot 2', $tenants->find(Ulid::fromString(self::SOUTH))?->name);
        self::assertCount(3, $pages);
        $api->reset();
        $pages->exchangeArray([]);
        self::assertNull($tenants->find(Ulid::fromString(self::NORTH)));
        self::assertCount(UserTenants::MAX_PAGES, $pages);
    }
}

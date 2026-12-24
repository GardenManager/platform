<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\AuditLog\Infrastructure\Http;

use DateTimeImmutable;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\AuditLog\Application\View\AuditEntries;
use GardenManager\Web\AuditLog\Application\View\AuditEntry;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use GardenManager\Web\AuditLog\Infrastructure\Http\HttpAuditLogApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Uid\Ulid;

#[CoversClass(HttpAuditLogApi::class)]
#[CoversClass(AuditEntries::class)]
#[CoversClass(AuditEntry::class)]
#[CoversClass(AuditLogFilter::class)]
final class HttpAuditLogApiTest extends TestCase
{
    private const string BASE_URI = 'https://api.test/audit/';
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string ENTRY = '01KCF8Y6K2V4N9R7T5W3X1Z0AB';
    private const array ITEM = [
        'id' => self::ENTRY,
        'occurredAt' => '2026-12-15T10:30:15Z',
        'actor' => 'service:identity',
        'onBehalfOf' => 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a',
        'action' => 'update',
        'resourceType' => 'identity.tenant',
        'resourceId' => '01934bd2-2f6c-4e7e-9e41-5b1d7c2a3e10',
        'before' => ['status' => 'active'],
        'after' => ['status' => 'suspended'],
        'traceId' => '4bf92f3577b34da6a3ce929d0e0e4736',
    ];

    public function testSendsTheFiltersThePageSizeAndTheCursorAndReadsTheEntries(): void
    {
        $urls = [];
        $api = new HttpAuditLogApi(new MockHttpClient(static function (string $method, string $url) use (&$urls): JsonMockResponse {
            $urls[] = $method . ' ' . $url;

            return new JsonMockResponse(['items' => [self::ITEM, [...self::ITEM, 'onBehalfOf' => null, 'action' => 'create', 'before' => null]], 'next' => 'n', 'previous' => 'p']);
        }, self::BASE_URI));
        $filter = new AuditLogFilter('service:identity', 'update', 'identity.tenant', self::TENANT, new DateTimeImmutable('2026-12-15 11:00:00+01:00'), new DateTimeImmutable('2026-12-16T00:00:00Z'));

        $entries = $api->entries(Ulid::fromString(self::TENANT), $filter, 'c1');

        self::assertSame(
            ['GET ' . self::BASE_URI . 'v1/tenants/' . self::TENANT . '/audit-entries?actor=service:identity&action=update&resourceType=identity.tenant&resourceId=' . self::TENANT . '&from=2026-12-15T10:00:00Z&to=2026-12-16T00:00:00Z&limit=20&cursor=c1'],
            $urls,
        );
        self::assertEquals(new AuditEntries([
            new AuditEntry(
                Ulid::fromString(self::ENTRY),
                new DateTimeImmutable('2026-12-15T10:30:15Z'),
                'service:identity',
                'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a',
                'update',
                'identity.tenant',
                Ulid::fromString('01934bd2-2f6c-4e7e-9e41-5b1d7c2a3e10'),
                ['status' => 'active'],
                ['status' => 'suspended'],
                '4bf92f3577b34da6a3ce929d0e0e4736',
            ),
            new AuditEntry(
                Ulid::fromString(self::ENTRY),
                new DateTimeImmutable('2026-12-15T10:30:15Z'),
                'service:identity',
                null,
                'create',
                'identity.tenant',
                Ulid::fromString('01934bd2-2f6c-4e7e-9e41-5b1d7c2a3e10'),
                null,
                ['status' => 'suspended'],
                '4bf92f3577b34da6a3ce929d0e0e4736',
            ),
        ], 'n', 'p'), $entries);
        $entry = $entries->items[0] ?? self::fail('no entry');
        self::assertSame('01JD5X4BVC9SZ9WGAV3NY2MFGG', $entry->resourceId?->toBase32());
        self::assertSame('UTC', $entry->occurredAt->getTimezone()->getName());
    }

    public function testTakesTheIdOfAResourceInTheRfc4122FormOfAnyUlid(): void
    {
        $api = new HttpAuditLogApi(new MockHttpClient(new JsonMockResponse(['items' => [[...self::ITEM, 'resourceId' => '01a27c16-c560-2ba4-140d-30ae29d022ee']], 'next' => null, 'previous' => null]), self::BASE_URI));

        $entries = $api->entries(Ulid::fromString(self::TENANT), new AuditLogFilter());

        self::assertSame('01M9Y1DHB05EJ1839GNRMX08QE', ($entries->items[0] ?? self::fail('no entry'))->resourceId?->toBase32());
    }

    public function testReadsTheSamePageOncePerRequest(): void
    {
        $calls = 0;
        $api = new HttpAuditLogApi(new MockHttpClient(static function () use (&$calls): JsonMockResponse {
            ++$calls;

            return new JsonMockResponse(['items' => [], 'next' => null, 'previous' => null]);
        }, self::BASE_URI));
        $tenant = Ulid::fromString(self::TENANT);

        $first = $api->entries($tenant, new AuditLogFilter(action: 'create'));
        self::assertSame($first, $api->entries($tenant, new AuditLogFilter(action: 'create')));
        $api->entries($tenant, new AuditLogFilter(action: 'create'), 'c1');
        $api->entries($tenant, new AuditLogFilter(action: 'delete'), 'c1');
        $api->reset();
        $api->entries($tenant, new AuditLogFilter(action: 'delete'), 'c1');

        self::assertSame(4, $calls);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidItems(): iterable
    {
        yield 'an id that is no ULID' => [[...self::ITEM, 'id' => 'x']];
        yield 'a time without a zone' => [[...self::ITEM, 'occurredAt' => '2026-12-15T10:30:15']];
        yield 'no actor' => [[...self::ITEM, 'actor' => null]];
        yield 'a number for the user a service acted for' => [[...self::ITEM, 'onBehalfOf' => 7]];
        yield 'an empty action' => [[...self::ITEM, 'action' => '']];
        yield 'a resource id that is no UUID' => [[...self::ITEM, 'resourceId' => 'tenant-1']];
        yield 'a resource id in capitals' => [[...self::ITEM, 'resourceId' => '01934BD2-2F6C-4E7E-9E41-5B1D7C2A3E10']];
        yield 'a list for the values before' => [[...self::ITEM, 'before' => ['active']]];
        yield 'a string for the values after' => [[...self::ITEM, 'after' => 'suspended']];
        yield 'no trace id' => [[...self::ITEM, 'traceId' => null]];
    }

    /**
     * @param array<string, mixed> $item
     */
    #[DataProvider('invalidItems')]
    public function testAnEntryThatIsNoneIsAnUnexpectedResponse(array $item): void
    {
        $api = new HttpAuditLogApi(new MockHttpClient(new JsonMockResponse(['items' => [$item], 'next' => null, 'previous' => null]), self::BASE_URI));

        $this->expectException(ApiTransportFailed::class);

        $api->entries(Ulid::fromString(self::TENANT), new AuditLogFilter());
    }
}

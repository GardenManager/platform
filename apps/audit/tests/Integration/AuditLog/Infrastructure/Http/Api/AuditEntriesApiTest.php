<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Http\Api;

use DateTimeImmutable;
use DateTimeZone;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQueryHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\AuditEntriesProvider;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\AuditEntryCursor;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\ResourceReadHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Audit\Tests\Fixture\Http\ApiRequests;
use GardenManager\Audit\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Platform\Api\Pagination\OpaqueCursor;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * GET /v1/tenants/{tenantId}/audit-entries with access tokens of the stub provider, over entries the system role
 * appended to the audit log of the test database.
 */
#[CoversClass(AuditEntriesProvider::class)]
#[CoversClass(ListAuditEntriesQueryHandler::class)]
#[CoversClass(DoctrineAuditEntryRepository::class)]
#[CoversClass(AuditEntryCursor::class)]
final class AuditEntriesApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string OTHER_ACTOR = 'user:9b0f4c2e-7d4a-5e3b-8c7d-9a1e2f3b4c5d';
    private const string SERVICE = 'service:identity';
    private const string READER = 'user:5a1c7e90-3b2d-5f4a-9e6b-8c7d6e5f4a3b';

    private KernelBrowser $client;
    private string $token;
    private Principal $principal;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The grants of the permission checker last as long as the kernel.
        $this->client->disableReboot();
        $user = TestUser::create();
        $this->token = $user->accessToken;
        $this->principal = $user->principal;
        $this->tenant = new Ulid();
        $this->grant($this->tenant);
    }

    public function testAnEntryShowsWhoChangedWhichResourceHowAndWhenInWhichTrace(): void
    {
        $resource = new Ulid();
        $created = StoredAuditEntries::add($this->tenant, self::at(1, 10, 0, 0), [
            'actor' => self::SERVICE,
            'on_behalf_of' => StoredAuditEntries::ACTOR,
            'action' => 'create',
            'resource_type' => 'identity.membership',
            'resource_id' => $resource,
            'before' => null,
            'after' => ['role' => 'owner', 'userId' => '41f00e5b-bb1e-517f-a24b-23cabd50aa4a'],
        ]);
        $changed = StoredAuditEntries::add($this->tenant, self::at(2, 8, 30, 15));

        self::assertSame([
            'items' => [
                [
                    'id' => $changed->toBase32(),
                    'occurredAt' => self::at(2, 8, 30, 15)->format('Y-m-d\TH:i:s\Z'),
                    'actor' => StoredAuditEntries::ACTOR,
                    'onBehalfOf' => null,
                    'action' => 'update',
                    'resourceType' => 'identity.tenant',
                    'resourceId' => $this->tenant->toRfc4122(),
                    'before' => ['status' => 'active'],
                    'after' => ['status' => 'suspended'],
                    'traceId' => StoredAuditEntries::TRACE_ID,
                ],
                [
                    'id' => $created->toBase32(),
                    'occurredAt' => self::at(1, 10, 0, 0)->format('Y-m-d\TH:i:s\Z'),
                    'actor' => self::SERVICE,
                    'onBehalfOf' => StoredAuditEntries::ACTOR,
                    'action' => 'create',
                    'resourceType' => 'identity.membership',
                    'resourceId' => $resource->toRfc4122(),
                    'before' => null,
                    'after' => ['role' => 'owner', 'userId' => '41f00e5b-bb1e-517f-a24b-23cabd50aa4a'],
                    'traceId' => StoredAuditEntries::TRACE_ID,
                ],
            ],
            'next' => null,
            'previous' => null,
        ], $this->list());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testOnlyTheEntriesOfTheTenantOfTheUrlAreListed(): void
    {
        $other = new Ulid();
        $this->grant($other);
        $ofThis = StoredAuditEntries::addAll($this->tenant, [[self::at(1), []], [self::at(2), []]]);
        $ofOther = StoredAuditEntries::addAll($other, [[self::at(1), []], [self::at(3), []]]);

        self::assertSame(self::base32(array_reverse($ofThis)), $this->ids($this->list()));
        self::assertSame(self::base32(array_reverse($ofOther)), $this->ids($this->list([], $other)));
        self::assertSame([], $this->ids($this->list(['resourceId' => (string) $other])), 'a filter does not reach into another tenant');
    }

    public function testASwitchToTheTenantIsNoChangeAndNoRead(): void
    {
        $ids = StoredAuditEntries::addAll($this->tenant, array_map(static fn(string $action, int $day): array => [self::at($day), ['action' => $action]], ['update', 'tenant-switch', 'read'], range(1, 3)));
        [$update, $switch, $read] = self::base32($ids) + [null, null, null];

        self::assertSame([$switch], $this->ids($this->list(['kind' => 'authentication'])));
        self::assertSame([$switch], $this->ids($this->list(['action' => 'tenant-switch'])));
        self::assertSame([$update], $this->ids($this->list(['kind' => 'change'])));
        self::assertSame([$read], $this->ids($this->list(['kind' => 'read'])));
    }

    /**
     * @param array<string, string> $filter
     * @param list<string>          $expected the entries that match, of those setUp's filterable() appends
     */
    #[DataProvider('filters')]
    public function testEachFilterAndTheirCombinationListOnlyTheEntriesThatMatchThem(array $filter, array $expected): void
    {
        $entries = $this->filterable();

        $query = array_map(static fn(string $value): string => $entries['values'][$value] ?? $value, $filter);
        $page = $this->list($query + ['limit' => '100']);

        self::assertResponseIsSuccessful();
        self::assertSame(array_map(static fn(string $name): string => $entries['ids'][$name] ?? self::fail('No entry ' . $name), $expected), $this->ids($page));
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function filters(): iterable
    {
        yield 'no filter' => [[], ['other-delete', 'service-membership', 'other-update', 'actor-create', 'list-read', 'tenant-read']];
        yield 'actor' => [['actor' => StoredAuditEntries::ACTOR], ['actor-create']];
        yield 'actor of a service' => [['actor' => self::SERVICE], ['service-membership']];
        yield 'action' => [['action' => 'delete'], ['other-delete']];
        yield 'the reads' => [['kind' => 'read'], ['list-read', 'tenant-read']];
        yield 'everything but the reads' => [['kind' => 'change'], ['other-delete', 'service-membership', 'other-update', 'actor-create']];
        yield 'the switches of the tenant, of which there is none' => [['kind' => 'authentication'], []];
        yield 'a kind and an action of the other' => [['kind' => 'change', 'action' => 'read'], []];
        yield 'resource type' => [['resourceType' => 'identity.membership'], ['service-membership']];
        yield 'resource id as a ULID' => [['resourceId' => 'tenant-ulid'], ['other-update', 'actor-create']];
        yield 'resource id as a UUID' => [['resourceId' => 'tenant-uuid'], ['other-update', 'actor-create']];
        yield 'from, inclusive' => [['from' => self::at(2)->format(DATE_RFC3339)], ['other-delete', 'service-membership', 'other-update']];
        yield 'to, exclusive' => [['to' => self::at(3)->format(DATE_RFC3339)], ['other-update', 'actor-create', 'list-read', 'tenant-read']];
        yield 'from and to in another zone' => [['from' => self::at(2)->setTimezone(new DateTimeZone('+05:30'))->format(DATE_RFC3339), 'to' => self::at(3, 0, 0, 1)->format('Y-m-d\TH:i:s\Z')], ['service-membership', 'other-update']];
        yield 'from in a zone beyond the offsets PostgreSQL takes' => [['from' => self::at(2)->setTimezone(new DateTimeZone('+16:00'))->format(DATE_RFC3339)], ['other-delete', 'service-membership', 'other-update']];
        yield 'from in the next month' => [['from' => StoredAuditEntries::month(1)->format(DATE_RFC3339)], ['other-delete']];
        yield 'every filter' => [[
            'actor' => self::OTHER_ACTOR,
            'action' => 'update',
            'resourceType' => 'identity.tenant',
            'resourceId' => 'tenant-ulid',
            'from' => self::at(2)->format(DATE_RFC3339),
            'to' => self::at(4)->format(DATE_RFC3339),
        ], ['other-update']];
        yield 'filters that nothing matches together' => [['actor' => self::SERVICE, 'action' => 'delete'], []];
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    #[DataProvider('invalidValues')]
    public function testAnInvalidValueIsAProblemThatNamesItsParameter(array $query, int $status, string $type, ?string $parameter): void
    {
        StoredAuditEntries::add($this->tenant, self::at(1));

        $problem = $this->list($query);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame([$type, $status], [$problem['type'] ?? null, $problem['status'] ?? null]);
        if (null !== $parameter) {
            $violations = $problem['violations'] ?? null;
            self::assertIsArray($violations);
            $parameters = array_map(static fn(mixed $violation): string => is_array($violation) && is_string($violation['propertyPath'] ?? null) ? $violation['propertyPath'] : self::fail('A violation names its parameter.'), $violations);
            self::assertSame([$parameter], array_values(array_unique($parameters)));
        }
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, int, string, string|null}>
     */
    public static function invalidValues(): iterable
    {
        yield 'an actor that is no principal' => [['actor' => 'alice'], 422, 'validation-failed', 'actor'];
        yield 'a user that is no UUID' => [['actor' => 'user:alice'], 422, 'validation-failed', 'actor'];
        yield 'an actor in upper case' => [['actor' => strtoupper(StoredAuditEntries::ACTOR)], 422, 'validation-failed', 'actor'];
        yield 'two actors' => [['actor' => [StoredAuditEntries::ACTOR, self::SERVICE]], 422, 'validation-failed', 'actor'];
        yield 'an unknown action' => [['action' => 'rename'], 422, 'validation-failed', 'action'];
        yield 'an unknown kind' => [['kind' => 'login'], 422, 'validation-failed', 'kind'];
        yield 'a resource type without its service' => [['resourceType' => 'tenant'], 422, 'validation-failed', 'resourceType'];
        yield 'a resource id that is no id' => [['resourceId' => '42'], 422, 'validation-failed', 'resourceId'];
        yield 'a time without a zone' => [['from' => '2026-12-01T00:00:00'], 422, 'validation-failed', 'from'];
        yield 'a day' => [['to' => '2026-12-01'], 422, 'validation-failed', 'to'];
        yield 'a time with a fraction' => [['from' => '2026-12-01T00:00:00.5Z'], 422, 'validation-failed', 'from'];
        yield 'a month that does not exist' => [['from' => '2026-13-01T00:00:00Z'], 422, 'validation-failed', 'from'];
        yield 'a day that does not exist' => [['to' => '2026-02-30T00:00:00Z'], 422, 'validation-failed', 'to'];
        yield 'an offset of a day' => [['from' => '2026-12-01T00:00:00+24:00'], 422, 'validation-failed', 'from'];
        yield 'an offset beyond an hour of a day' => [['from' => '2026-12-01T00:00:00+99:99'], 422, 'validation-failed', 'from'];
        yield 'the year 0' => [['from' => '0000-01-01T00:00:00Z'], 422, 'validation-failed', 'from'];
        yield 'a year 0 in UTC' => [['from' => '0001-01-01T00:30:00+01:00'], 422, 'validation-failed', 'from'];
        yield 'a year after 9999 in UTC' => [['to' => '9999-12-31T23:00:00-05:00'], 422, 'validation-failed', 'to'];
        yield 'a range that ends where it starts' => [['from' => '2026-12-01T00:00:00Z', 'to' => '2026-12-01T01:00:00+01:00'], 422, 'validation-failed', 'to'];
        yield 'a range that ends before it starts' => [['from' => '2026-12-02T00:00:00Z', 'to' => '2026-12-01T00:00:00Z'], 422, 'validation-failed', 'to'];
        yield 'no entries on a page' => [['limit' => '0'], 422, 'validation-failed', 'limit'];
        yield 'more entries than a page holds' => [['limit' => '101'], 422, 'validation-failed', 'limit'];
        yield 'a limit that is no number' => [['limit' => 'ten'], 422, 'validation-failed', 'limit'];
        yield 'a cursor that the list did not give' => [['cursor' => 'garbage'], 400, 'cursor-invalid', null];
        yield 'a cursor before 1970' => [['cursor' => OpaqueCursor::encode('a-99999999999.' . new Ulid())], 400, 'cursor-invalid', null];
        yield 'a cursor of another list' => [['cursor' => OpaqueCursor::encode('a' . new Ulid())], 400, 'cursor-invalid', null];
        yield 'two cursors' => [['cursor' => ['a', 'b']], 400, 'cursor-invalid', null];
        yield 'a parameter that the list does not take' => [['resource' => 'identity.tenant'], 400, 'bad-request', null];
    }

    #[TestWith(['actor=', 'actor'])]
    #[TestWith(['resourceType=', 'resourceType'])]
    #[TestWith(['resourceId=', 'resourceId'])]
    #[TestWith(['resourceId', 'resourceId'])]
    #[TestWith(['action=', 'action'])]
    #[TestWith(['from=', 'from'])]
    #[TestWith(['to', 'to'])]
    #[TestWith(['limit=', 'limit'])]
    public function testAnEmptyValueIsAProblemThatNamesItsParameter(string $query, string $parameter): void
    {
        $problem = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/audit-entries?%s', $this->tenant, $query), $this->token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        $violations = $problem['violations'] ?? null;
        self::assertIsArray($violations);
        $parameters = array_map(static fn(mixed $violation): string => is_array($violation) && is_string($violation['propertyPath'] ?? null) ? $violation['propertyPath'] : self::fail('A violation names its parameter.'), $violations);
        self::assertSame([$parameter], array_values(array_unique($parameters)));
    }

    public function testACursorOfAnotherListIsTheSharedCursorInvalidProblem(): void
    {
        $tenantCursor = OpaqueCursor::encode('a' . new Ulid());
        $problem = $this->list(['cursor' => $tenantCursor]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['type' => 'cursor-invalid', 'title' => 'Invalid cursor', 'status' => 400, 'detail' => 'The cursor is not one that this list gave; start again from the first page.'], $problem);
    }

    public function testAnEmptyCursorIsAnInvalidCursor(): void
    {
        $problem = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/audit-entries?cursor=', $this->tenant), $this->token);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('cursor-invalid', $problem['type'] ?? null);
    }

    public function testFollowingTheNextCursorsListsEveryEntryOnceNewestFirstWhileEntriesAreAppended(): void
    {
        // 23 entries, two in each second, so that the id orders the entries of a second.
        $times = array_map(static fn(int $index): DateTimeImmutable => self::at(1, 12, intdiv($index, 2)), range(0, 22));
        $original = StoredAuditEntries::addAll($this->tenant, array_map(static fn(DateTimeImmutable $time): array => [$time, []], $times));
        $byId = array_combine(self::base32($original), $times);

        $pages = [];
        $page = $this->list(['limit' => '5']);
        $pages[] = $this->ids($page);
        // Appended meanwhile: one newer than every entry, one in the second of the last entry of the first page, which
        // comes before that entry, and one in the second of the oldest entry, which comes after the cursor.
        $newer = StoredAuditEntries::add($this->tenant, self::at(1, 13));
        $sameSecond = StoredAuditEntries::add($this->tenant, $byId[$pages[0][4] ?? self::fail('The first page is full.')] ?? self::fail('The entry was appended.'));
        $older = StoredAuditEntries::add($this->tenant, $times[0]);
        while (is_string($page['next'] ?? null)) {
            $page = $this->list(['limit' => '5', 'cursor' => $page['next']]);
            self::assertResponseIsSuccessful();
            $pages[] = $this->ids($page);
            StoredAuditEntries::add($this->tenant, self::at(1, 14));
        }

        $listed = array_merge(...$pages);
        self::assertGreaterThan(3, count($pages));
        self::assertSame(array_unique($listed), $listed, 'no entry is listed twice');
        self::assertSame([], array_diff(self::base32($original), $listed), 'every entry is listed');
        self::assertContains($older->toBase32(), $listed, 'an entry appended after the cursor is listed');
        self::assertNotContains($newer->toBase32(), $listed);
        self::assertNotContains($sameSecond->toBase32(), $listed);
        $expected = self::base32(array_reverse($original));
        // The oldest second holds the first two entries and the one appended, whose id is the greatest of the three.
        array_splice($expected, 21, 0, [$older->toBase32()]);
        self::assertSame($expected, $listed, 'newest first, the entries of one second by their ids');
        self::assertSame([5, 5, 5, 5, 4], array_map(count(...), $pages));
    }

    public function testThePreviousCursorsLeadBackToTheEarlierPages(): void
    {
        StoredAuditEntries::addAll($this->tenant, array_map(static fn(int $index): array => [self::at(1, 12, intdiv($index, 3)), []], range(0, 11)));

        $first = $this->list(['limit' => '4']);
        $second = $this->list(['limit' => '4', 'cursor' => self::text($first, 'next')]);
        $third = $this->list(['limit' => '4', 'cursor' => self::text($second, 'next')]);
        $backToSecond = $this->list(['limit' => '4', 'cursor' => self::text($third, 'previous')]);
        $backToFirst = $this->list(['limit' => '4', 'cursor' => self::text($backToSecond, 'previous')]);

        self::assertNull(self::cursor($first, 'previous'));
        self::assertNull(self::cursor($third, 'next'));
        self::assertSame($this->ids($second), $this->ids($backToSecond));
        self::assertSame([self::cursor($second, 'next'), self::cursor($second, 'previous')], [self::cursor($backToSecond, 'next'), self::cursor($backToSecond, 'previous')]);
        self::assertSame($this->ids($first), $this->ids($backToFirst));
        self::assertNull(self::cursor($backToFirst, 'previous'));
        self::assertSame(self::cursor($first, 'next'), self::cursor($backToFirst, 'next'));
    }

    public function testTheFiltersApplyOnEveryPage(): void
    {
        $entries = [];
        foreach (range(0, 9) as $index) {
            $entries[] = [self::at(1, 12, $index), ['action' => 0 === $index % 2 ? 'create' : 'delete']];
        }
        $ids = StoredAuditEntries::addAll($this->tenant, $entries);

        $first = $this->list(['action' => 'create', 'limit' => '3']);
        $second = $this->list(['action' => 'create', 'limit' => '3', 'cursor' => self::text($first, 'next')]);

        $created = self::base32(array_reverse(array_values(array_filter($ids, static fn(int $index): bool => 0 === $index % 2, ARRAY_FILTER_USE_KEY))));
        self::assertSame(array_slice($created, 0, 3), $this->ids($first));
        self::assertSame(array_slice($created, 3, 2), $this->ids($second));
        self::assertNull(self::cursor($second, 'next'));
    }

    public function testReadingTheAuditLogIsASensitiveReadOfItsOwn(): void
    {
        $entries = StoredAuditEntries::addAll($this->tenant, [[self::at(1), []], [self::at(2), []]]);

        $this->list(['resourceType' => 'identity.tenant', 'limit' => '10']);

        self::assertResponseIsSuccessful();
        $payloads = AuditLogTables::outboxOf($this->tenant, ResourceReadHandler::TYPE);
        self::assertCount(1, $payloads);
        $event = json_decode($payloads[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertSame((string) $this->principal, $event['actor'] ?? null);
        self::assertSame([
            'tier' => 'sensitive',
            'route' => 'audit_entries',
            'resourceType' => 'audit.entry',
            'filter' => ['resourceType' => 'identity.tenant'],
            'count' => 2,
            'ids' => array_map(static fn(Ulid $id): string => $id->toRfc4122(), array_reverse($entries)),
        ], $event['data'] ?? null);
    }

    public function testAReadWhoseRecordCannotBeWrittenAnswersAnErrorAndNoEntry(): void
    {
        StoredAuditEntries::add($this->tenant, self::at(1));

        AuditLogTables::withoutOutboxRows(function (): void {
            $problem = $this->list();

            self::assertResponseStatusCodeSame(500);
            self::assertSame('internal-server-error', $problem['type'] ?? null);
            self::assertArrayNotHasKey('items', $problem);
        });

        $this->list();
        self::assertResponseIsSuccessful();
    }

    public function testACallerWhoIsNoMemberOfTheTenantIsRefusedByTheMembershipGate(): void
    {
        $other = new Ulid();
        StoredAuditEntries::add($other, self::at(1));

        $problem = $this->list([], $other);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['tenant-access-revoked', 'Tenant access revoked', 403], [$problem['type'] ?? null, $problem['title'] ?? null, $problem['status'] ?? null]);
        self::assertArrayNotHasKey('items', $problem);
    }

    public function testAMemberWithoutThePermissionIsAPermissionDeniedProblem(): void
    {
        $other = new Ulid();
        StoredAuditEntries::add($other, self::at(1));
        TestUser::member(self::getContainer(), $this->principal, $other);

        $problem = $this->list([], $other);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['permission-denied', 'Permission denied', 403], [$problem['type'] ?? null, $problem['title'] ?? null, $problem['status'] ?? null]);
        self::assertArrayNotHasKey('items', $problem);
    }

    public function testARequestWithoutAnAccessTokenIsAnUnauthenticatedProblem(): void
    {
        $problem = self::call($this->client, 'GET', sprintf('/v1/tenants/%s/audit-entries', $this->tenant));

        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $problem['type'] ?? null);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testATenantThatIsNoUlidIsNotFound(): void
    {
        $problem = self::call($this->client, 'GET', '/v1/tenants/not-a-tenant/audit-entries', $this->token);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not-found', $problem['type'] ?? null);
    }

    /**
     * Four entries of the tenant: by the user of StoredAuditEntries, by another user and by a service, of the tenant and
     * of a membership, in the current month and the next.
     *
     * @return array{ids: array<string, string>, values: array<string, string>} the entries by name, and the values that
     *                                                                         the names tenant-ulid and tenant-uuid stand for
     */
    private function filterable(): array
    {
        $membership = new Ulid();
        $ids = [
            'tenant-read' => StoredAuditEntries::add($this->tenant, self::at(1), ['actor' => self::READER, 'action' => 'read', 'resource_type' => 'garden.bed', 'resource_id' => new Ulid(), 'before' => null]),
            'list-read' => StoredAuditEntries::add($this->tenant, self::at(1, 1), ['actor' => self::READER, 'action' => 'sensitive-read', 'resource_type' => 'garden.bed', 'resource_id' => null, 'before' => null]),
            'actor-create' => StoredAuditEntries::add($this->tenant, self::at(1, 2), ['action' => 'create', 'before' => null]),
            'other-update' => StoredAuditEntries::add($this->tenant, self::at(2, 12), ['actor' => self::OTHER_ACTOR]),
            'service-membership' => StoredAuditEntries::add($this->tenant, self::at(3), ['actor' => self::SERVICE, 'on_behalf_of' => StoredAuditEntries::ACTOR, 'resource_type' => 'identity.membership', 'resource_id' => $membership]),
            'other-delete' => StoredAuditEntries::add($this->tenant, StoredAuditEntries::month(1)->modify('+1 hour'), ['actor' => self::OTHER_ACTOR, 'action' => 'delete', 'resource_id' => $membership, 'after' => null]),
        ];

        return [
            'ids' => array_map(static fn(Ulid $id): string => $id->toBase32(), $ids),
            'values' => ['tenant-ulid' => $this->tenant->toBase32(), 'tenant-uuid' => $this->tenant->toRfc4122()],
        ];
    }

    private function grant(Ulid $tenant): void
    {
        TestUser::member(self::getContainer(), $this->principal, $tenant);
        TestUser::allow(self::getContainer(), $this->principal, 'can_view_audit_log', $tenant);
    }

    /**
     * @param array<string, string|list<string>> $query
     *
     * @return array<array-key, mixed>
     */
    private function list(array $query = [], ?Ulid $tenant = null): array
    {
        $uri = sprintf('/v1/tenants/%s/audit-entries', $tenant ?? $this->tenant);

        return self::call($this->client, 'GET', [] === $query ? $uri : $uri . '?' . http_build_query($query), $this->token);
    }

    /**
     * @param array<array-key, mixed> $page
     *
     * @return list<string>
     */
    private function ids(array $page): array
    {
        $items = $page['items'] ?? null;
        self::assertIsArray($items, 'a page has items');

        return array_values(array_map(static fn(mixed $item): string => is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : self::fail('an item has an id'), $items));
    }

    /**
     * @param array<array-key, mixed> $page
     */
    private static function cursor(array $page, string $key): ?string
    {
        self::assertArrayHasKey($key, $page);
        $cursor = $page[$key];
        self::assertTrue(null === $cursor || is_string($cursor), sprintf('the %s cursor is a string or null', $key));

        return $cursor;
    }

    /**
     * @param array<array-key, mixed> $page
     */
    private static function text(array $page, string $key): string
    {
        $value = $page[$key] ?? null;
        self::assertIsString($value, sprintf('the page has a %s cursor', $key));

        return $value;
    }

    /**
     * @param list<Ulid> $ids
     *
     * @return list<string>
     */
    private static function base32(array $ids): array
    {
        return array_map(static fn(Ulid $id): string => $id->toBase32(), $ids);
    }

    /**
     * An instant of the current month in UTC: day $day at $hour:$minute:$second.
     */
    private static function at(int $day, int $hour = 0, int $minute = 0, int $second = 0): DateTimeImmutable
    {
        return StoredAuditEntries::month()->modify(sprintf('+%d days', $day - 1))->setTime($hour, $minute, $second);
    }
}

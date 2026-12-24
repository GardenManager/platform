<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Http\Api;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Application\Query\AuditEntryPages;
use GardenManager\Audit\AuditLog\Application\Query\ListCellAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Application\Query\ListCellAuditEntriesQueryHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\AuditPageRequest;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\CellAuditEntriesProvider;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\AccessDeniedHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Messaging\ResourceReadHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineCellAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Audit\Tests\Fixture\Http\ApiRequests;
use GardenManager\Audit\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * GET /v1/cell/audit-entries against the PostgreSQL and the OpenFGA of the test run: the operator of the cell pages
 * through its entries, everybody else is refused, and both are recorded in the cell. Each test selects its entries by an
 * actor of its own, as the cell is one.
 */
#[CoversClass(CellAuditEntriesProvider::class)]
#[CoversClass(AuditPageRequest::class)]
#[CoversClass(ListCellAuditEntriesQueryHandler::class)]
#[CoversClass(AuditEntryPages::class)]
#[CoversClass(DoctrineCellAuditEntryRepository::class)]
final class CellAuditEntriesApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string PATH = '/v1/cell/audit-entries';

    private KernelBrowser $client;
    private TestUser $operator;
    private string $actor;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->operator = TestUser::create();
        TestUser::operator(self::getContainer(), $this->operator->principal);
        $this->actor = 'service:a' . strtolower((string) new Ulid());
    }

    public function testTheOperatorListsTheEntriesOfTheCellNewestFirst(): void
    {
        $organization = new Ulid();
        [$created, $denied] = StoredAuditEntries::addAll(null, [
            [self::at(1), ['actor' => $this->actor, 'action' => 'create', 'resource_type' => 'identity.organization', 'resource_id' => $organization, 'before' => null, 'after' => ['name' => '[masked]']]],
            [self::at(2), ['actor' => $this->actor, 'action' => 'access-denied', 'resource_type' => 'identity.organization', 'resource_id' => $organization, 'before' => null, 'after' => ['permission' => 'can_create_tenant']]],
        ]) + [null, null];
        self::assertNotNull($created);
        self::assertNotNull($denied);

        $page = $this->list(['actor' => $this->actor]);

        self::assertResponseIsSuccessful();
        $common = ['actor' => $this->actor, 'onBehalfOf' => null];
        $resource = ['resourceType' => 'identity.organization', 'resourceId' => $organization->toRfc4122(), 'before' => null];
        self::assertSame([
            'items' => [
                ['id' => $denied->toBase32(), 'occurredAt' => self::at(2)->format('Y-m-d\TH:i:s\Z'), ...$common, 'action' => 'access-denied', ...$resource, 'after' => ['permission' => 'can_create_tenant'], 'traceId' => StoredAuditEntries::TRACE_ID],
                ['id' => $created->toBase32(), 'occurredAt' => self::at(1)->format('Y-m-d\TH:i:s\Z'), ...$common, 'action' => 'create', ...$resource, 'after' => ['name' => '[masked]'], 'traceId' => StoredAuditEntries::TRACE_ID],
            ],
            'next' => null,
            'previous' => null,
        ], $page);
        self::assertSame([$created->toBase32()], self::ids($this->list(['actor' => $this->actor, 'action' => 'create'])));
    }

    public function testTheKindSelectsTheLoginsAndLogoutsTheChangesOrTheReads(): void
    {
        $ids = StoredAuditEntries::addAll(null, array_map(fn(string $action, int $day): array => [self::at($day), ['actor' => $this->actor, 'action' => $action]], ['login', 'update', 'sensitive-read', 'logout'], range(1, 4)));
        [$login, $update, $read, $logout] = array_map(static fn(Ulid $id): string => $id->toBase32(), $ids) + [null, null, null, null];

        self::assertSame([$logout, $login], self::ids($this->list(['actor' => $this->actor, 'kind' => 'authentication'])));
        self::assertSame([$update], self::ids($this->list(['actor' => $this->actor, 'kind' => 'change'])));
        self::assertSame([$read], self::ids($this->list(['actor' => $this->actor, 'kind' => 'read'])));
        self::assertSame([$login], self::ids($this->list(['actor' => $this->actor, 'action' => 'login'])));
    }

    public function testTheCursorsLeadThroughEveryEntryOnceAndBack(): void
    {
        $ids = StoredAuditEntries::addAll(null, array_map(fn(int $day): array => [self::at($day), ['actor' => $this->actor]], range(1, 5)));
        $expected = array_map(static fn(Ulid $id): string => $id->toBase32(), array_reverse($ids));

        $first = $this->list(['actor' => $this->actor, 'limit' => '2']);
        $second = $this->list(['actor' => $this->actor, 'limit' => '2', 'cursor' => self::cursor($first, 'next')]);
        $third = $this->list(['actor' => $this->actor, 'limit' => '2', 'cursor' => self::cursor($second, 'next')]);
        $back = $this->list(['actor' => $this->actor, 'limit' => '2', 'cursor' => self::cursor($third, 'previous')]);

        self::assertSame($expected, [...self::ids($first), ...self::ids($second), ...self::ids($third)]);
        self::assertSame([null, null], [$first['previous'] ?? null, $third['next'] ?? null]);
        self::assertSame($second, $back);
    }

    public function testNeitherLogShowsAnEntryOfTheOther(): void
    {
        $tenant = new Ulid();
        TestUser::member(self::getContainer(), $this->operator->principal, $tenant);
        TestUser::allow(self::getContainer(), $this->operator->principal, 'can_view_audit_log', $tenant);
        $ofTenant = StoredAuditEntries::add($tenant, self::at(1), ['actor' => $this->actor]);
        [$ofCell] = StoredAuditEntries::addAll(null, [[self::at(1), ['actor' => $this->actor]]]) + [null];

        self::assertSame([(string) $ofCell], self::ids($this->list(['actor' => $this->actor])));
        self::assertSame([(string) $ofTenant], self::ids(self::call($this->client, 'GET', sprintf('/v1/tenants/%s/audit-entries?actor=%s', $tenant, $this->actor), $this->operator->accessToken)));
    }

    public function testEverybodyElseIsRefusedAndTheDenialIsRecordedInTheCell(): void
    {
        $tenant = new Ulid();
        $owner = TestUser::create();
        TestUser::member(self::getContainer(), $owner->principal, $tenant);
        TestUser::allow(self::getContainer(), $owner->principal, 'can_view_audit_log', $tenant);
        $organizationAdmin = TestUser::create();
        TestUser::organizationAdmin(self::getContainer(), $organizationAdmin->principal, $tenant);
        StoredAuditEntries::addAll(null, [[self::at(1), ['actor' => $this->actor]]]);

        foreach (['a viewer of the audit log of a tenant' => $owner, 'an admin of an organization' => $organizationAdmin, 'anybody' => TestUser::create()] as $who => $user) {
            $problem = $this->list([], $user);

            self::assertResponseStatusCodeSame(403, $who);
            self::assertSame('permission-denied', $problem['type'] ?? null, $who);
            self::assertArrayNotHasKey('items', $problem, $who);
            self::assertEquals([[
                'permission' => 'can_view_audit_log',
                'object' => 'cell:' . (is_string($_SERVER['CELL_NAMESPACE'] ?? null) ? $_SERVER['CELL_NAMESPACE'] : ''),
                'deniedBy' => 'permission',
                'route' => 'cell_audit_entries',
                'messageClass' => ListCellAuditEntriesQuery::class,
            ]], $this->recorded(AccessDeniedHandler::CELL_TYPE, $user), $who);
        }
    }

    public function testWithoutAnAccessTokenTheAnswerIsAnUnauthenticatedProblem(): void
    {
        $problem = self::call($this->client, 'GET', self::PATH);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $problem['type'] ?? null);
    }

    public function testReadingTheLogIsASensitiveReadOfTheCell(): void
    {
        $ids = StoredAuditEntries::addAll(null, [[self::at(1), ['actor' => $this->actor]]]);

        $this->list(['actor' => $this->actor, 'limit' => '10']);

        self::assertResponseIsSuccessful();
        self::assertEquals([[
            'tier' => 'sensitive',
            'route' => 'cell_audit_entries',
            'resourceType' => 'audit.cell-entry',
            'filter' => ['actor' => $this->actor],
            'count' => 1,
            'ids' => array_map(static fn(Ulid $id): string => $id->toRfc4122(), $ids),
        ]], $this->recorded(ResourceReadHandler::CELL_TYPE, $this->operator));
    }

    public function testAReadWhoseRecordCannotBeWrittenAnswersAnErrorAndNoEntry(): void
    {
        AuditLogTables::withoutOutboxRows(function (): void {
            $problem = $this->list();

            self::assertResponseStatusCodeSame(500);
            self::assertArrayNotHasKey('items', $problem);
        });
    }

    public function testAnInvalidFilterAnUnknownParameterAndAnInvalidCursorAreProblems(): void
    {
        foreach (['action=burn' => [422, 'validation-failed'], 'tenant=x' => [400, 'bad-request'], 'cursor=x' => [400, 'cursor-invalid']] as $query => [$status, $type]) {
            $problem = self::call($this->client, 'GET', self::PATH . '?' . $query, $this->operator->accessToken);

            self::assertResponseStatusCodeSame($status, $query);
            self::assertSame($type, $problem['type'] ?? null, $query);
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<array-key, mixed>
     */
    private function list(array $query = [], ?TestUser $user = null): array
    {
        return self::call($this->client, 'GET', self::PATH . ([] === $query ? '' : '?' . http_build_query($query)), ($user ?? $this->operator)->accessToken);
    }

    /**
     * The data of the events of the cell of the type in the outbox whose actor is the user.
     *
     * @return list<mixed>
     */
    private function recorded(string $type, TestUser $user): array
    {
        $recorded = [];
        foreach (AuditLogTables::outboxOf(null, $type) as $payload) {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            if ((string) $user->principal === ($event['actor'] ?? null)) {
                self::assertArrayNotHasKey('tenant', $event);
                $recorded[] = $event['data'] ?? null;
            }
        }

        return $recorded;
    }

    /**
     * @param array<array-key, mixed> $page
     *
     * @return list<string>
     */
    private static function ids(array $page): array
    {
        self::assertIsArray($page['items'] ?? null);

        return array_values(array_map(static fn(mixed $item): string => is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : self::fail('An item has no id.'), $page['items']));
    }

    /**
     * @param array<array-key, mixed> $page
     */
    private static function cursor(array $page, string $name): string
    {
        self::assertIsString($page[$name] ?? null);

        return $page[$name];
    }

    private static function at(int $day): DateTimeImmutable
    {
        return StoredAuditEntries::month()->modify(sprintf('+%d days', $day - 1));
    }
}

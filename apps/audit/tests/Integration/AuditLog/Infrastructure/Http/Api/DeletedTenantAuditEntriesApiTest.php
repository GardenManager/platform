<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Http\Api;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use GardenManager\Audit\AuditLog\Application\Command\CloseAuditLogCommand;
use GardenManager\Audit\AuditLog\Application\Command\CloseAuditLogCommandHandler;
use GardenManager\Audit\AuditLog\Application\Query\ListDeletedTenantAuditEntriesQueryHandler;
use GardenManager\Audit\AuditLog\Infrastructure\Console\PurgeDeletedTenantsCommand;
use GardenManager\Audit\AuditLog\Infrastructure\Http\Api\DeletedTenantAuditEntriesProvider;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineDeletedTenantRepository;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\SystemDeletedTenants;
use GardenManager\Audit\Tests\Fixture\AuditLog\AuditLogTables;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Audit\Tests\Fixture\Http\ApiRequests;
use GardenManager\Audit\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;

/**
 * The rule for the audit log of a deleted tenant, against the PostgreSQL and the OpenFGA of the test run: its entries stay
 * until the retention drops their month, late ones included, only the operator of the cell reads them, and then nothing
 * names the tenant any more.
 */
#[CoversClass(DeletedTenantAuditEntriesProvider::class)]
#[CoversClass(ListDeletedTenantAuditEntriesQueryHandler::class)]
#[CoversClass(CloseAuditLogCommandHandler::class)]
#[CoversClass(DoctrineDeletedTenantRepository::class)]
#[CoversClass(SystemDeletedTenants::class)]
#[CoversClass(PurgeDeletedTenantsCommand::class)]
final class DeletedTenantAuditEntriesApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private TestUser $operator;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->operator = TestUser::create();
        TestUser::operator(self::getContainer(), $this->operator->principal);
        $this->tenant = new Ulid();
    }

    public function testTheOperatorReadsTheLogOfADeletedTenantWithTheEntriesThatArrivedLateAndTheReadIsAFactOfTheCell(): void
    {
        $kept = StoredAuditEntries::add($this->tenant, new DateTimeImmutable('-2 minutes'));
        StoredAuditEntries::add(new Ulid(), new DateTimeImmutable('-1 minute'));
        $this->close();
        $this->close();
        $late = StoredAuditEntries::add($this->tenant, new DateTimeImmutable('-1 minute'), ['action' => 'delete']);

        self::assertSame([(string) $late, (string) $kept], $this->ids($this->entries()));
        self::assertResponseIsSuccessful();
        self::assertSame([(string) $late], $this->ids($this->entries('?action=delete')));

        $reads = $this->outboxOf($this->operator->principal);
        self::assertSame(['audit.cell-resource.read.v1', 'audit.cell-resource.read.v1'], array_column($reads, 'type'));
        self::assertSame([null, null], array_column($reads, 'tenant_id'));
        self::assertStringContainsString(sprintf('"filter":{"id":"%s","action":"delete"}', $this->tenant), str_replace(['": ', ', "'], ['":', ',"'], $reads[1]['payload'] ?? ''));
    }

    public function testATenantThatIsStillThereIsNotFoundAndAnybodyElseIsRefusedInTheLogOfTheCell(): void
    {
        StoredAuditEntries::add($this->tenant, new DateTimeImmutable('-1 minute'));

        self::assertSame('deleted-tenant-not-found', $this->entries()['type'] ?? null);
        self::assertResponseStatusCodeSame(404);

        $this->close();
        $owner = TestUser::create();
        TestUser::organizationAdmin(self::getContainer(), $owner->principal, $this->tenant);
        self::assertSame('permission-denied', $this->entries(user: $owner)['type'] ?? null);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([['type' => 'audit.cell-access.denied.v1', 'tenant_id' => null]], array_map(static fn(array $event): array => ['type' => $event['type'], 'tenant_id' => $event['tenant_id']], $this->outboxOf($owner->principal)));
    }

    public function testADeletedTenantIsForgottenOnceItsLastEntryAndTheTimeForLateOnesAreGone(): void
    {
        $month = StoredAuditEntries::month(-30);
        $partition = AuditLogTables::createPartition($month);
        self::assertNotNull($partition);
        StoredAuditEntries::add($this->tenant, $month);
        $empty = new Ulid();
        $this->close();
        $this->close($empty);

        $this->purge();
        self::assertSame([1, 1], [$this->known($this->tenant), $this->known($empty)], 'An entry may still arrive.');

        self::system()->executeStatement("UPDATE deleted_tenant SET deleted_at = deleted_at - interval '31 days'");
        $this->purge();
        self::assertSame([1, 0], [$this->known($this->tenant), $this->known($empty)], 'The log of the first one is still there.');

        // As the partition job does with the whole month once the retention passed it.
        AuditLogTables::dropPartition($partition);
        $this->purge();
        self::assertSame(0, $this->known($this->tenant));
        self::assertSame('deleted-tenant-not-found', $this->entries()['type'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function entries(string $query = '', ?TestUser $user = null): array
    {
        return self::call($this->client, 'GET', sprintf('/v1/cell/deleted-tenants/%s/audit-entries%s', $this->tenant, $query), ($user ?? $this->operator)->accessToken);
    }

    /**
     * @param array<array-key, mixed> $page
     *
     * @return list<mixed>
     */
    private function ids(array $page): array
    {
        self::assertIsArray($page['items'] ?? null);

        return array_column($page['items'], 'id');
    }

    private function close(?Ulid $tenant = null): void
    {
        [$context, $transaction, $commands] = [self::getContainer()->get(TenantContext::class), self::getContainer()->get(TenantTransaction::class), self::getContainer()->get(CommandBus::class)];
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        $context->reset();
        $context->enter($tenant ?? $this->tenant);
        try {
            $transaction->run(fn() => $commands->dispatch(new CloseAuditLogCommand(Principal::service('audit'), $tenant ?? $this->tenant)));
        } finally {
            $context->reset();
        }
    }

    private function purge(): void
    {
        $purge = new CommandTester(new Application($this->client->getKernel())->find('audit:deleted-tenants:purge'));
        self::assertSame(0, $purge->execute([]), $purge->getDisplay());
    }

    private function known(Ulid $tenant): int
    {
        $count = self::system()->fetchOne('SELECT count(*) FROM deleted_tenant WHERE tenant_id = ?', [$tenant->toRfc4122()]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return list<array{type: string, tenant_id: string|null, payload: string}>
     */
    private function outboxOf(Principal $principal): array
    {
        /** @var list<array{type: string, tenant_id: string|null, payload: string}> */
        return self::system()->fetchAllAssociative("SELECT type, tenant_id, payload FROM outbox WHERE payload->>'actor' = ? ORDER BY position", [(string) $principal]);
    }

    private static function system(): Connection
    {
        $system = self::getContainer()->get(SystemConnection::class);
        self::assertInstanceOf(SystemConnection::class, $system);

        return $system;
    }
}

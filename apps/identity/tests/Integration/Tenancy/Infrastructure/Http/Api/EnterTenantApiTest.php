<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\RecordTenantSwitchCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\EnterTenantProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenantSwitchAudit;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/tenants/{tenantId}/me/session: one audit event of the tenant per call of someone who may view it, in the
 * outbox of identity_test.
 */
#[CoversClass(EnterTenantProcessor::class)]
#[CoversClass(RecordTenantSwitchCommandHandler::class)]
#[CoversClass(OutboxTenantSwitchAudit::class)]
final class EnterTenantApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    private KernelBrowser $client;
    private string $token;
    private Uuid $principal;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Quince Example', 'email' => 'quince@example.com']);
        $this->principal = AuthorizationTuples::principalOf($this->token);
    }

    public function testASwitchIsOneAuditEventOfTheTenantThatNamesTheUserByTheirPrincipalIdOnly(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        StoredTenants::addMember(self::getContainer(), $tenant, $this->principal);

        $this->client->request('POST', self::session($tenant), server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'HTTP_TRACEPARENT' => sprintf('00-%s-00f067aa0ba902b7-01', self::TRACE_ID)]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $rows = $this->switches($tenant);
        self::assertCount(1, $rows);
        self::assertSame($tenant->toRfc4122(), $rows[0]['tenant_id']);
        self::assertDoesNotMatchRegularExpression('/quince|@|127[.]0[.]0[.]1/i', $rows[0]['payload']);
        $event = json_decode($rows[0]['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 8) . '/contracts/events', OutboxTenantSwitchAudit::TYPE)->assertProduced($event);
        self::assertSame([(string) $tenant, 'user:' . $this->principal->toRfc4122()], [$event->tenant ?? null, $event->actor ?? null]);
        self::assertIsString($event->traceparent ?? null);
        self::assertStringStartsWith('00-' . self::TRACE_ID . '-', $event->traceparent);
        self::assertEquals((object) ['action' => 'tenant-switch', 'userId' => $this->principal->toRfc4122()], $event->data ?? null);
    }

    public function testAnAdminOfTheOrganizationEntersWithoutAMembership(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());
        $organization = new Ulid();
        AuthorizationTuples::tenantOf(self::getContainer(), $tenant, $organization);
        AuthorizationTuples::organizationAdmin(self::getContainer(), $organization, $this->principal);

        self::call($this->client, 'POST', self::session($tenant), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->switches($tenant));
    }

    public function testSomeoneWhoMayNotViewTheTenantLeavesNoSwitch(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::v4());

        $problem = self::call($this->client, 'POST', self::session($tenant), $this->token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame([], $this->switches($tenant));
    }

    public function testASuspendedTenantIsNotEntered(): void
    {
        $tenant = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, $this->principal);

        $problem = self::call($this->client, 'POST', self::session($tenant), $this->token);

        self::assertSame([403, 'tenant-suspended'], [$this->client->getResponse()->getStatusCode(), $problem['type'] ?? null]);
        self::assertSame([], $this->switches($tenant));
    }

    private static function session(Ulid $tenant): string
    {
        return sprintf('/v1/tenants/%s/me/session', $tenant);
    }

    /**
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function switches(Ulid $tenant): array
    {
        return array_values(array_filter(TenancyRows::eventsOf($this->principal, tenantId: $tenant), static fn(array $row): bool => OutboxTenantSwitchAudit::TYPE === $row['type']));
    }
}

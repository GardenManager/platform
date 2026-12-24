<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Http\Api;

use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Application\Command\RecordLoginCommandHandler;
use GardenManager\Identity\User\Infrastructure\Http\Api\SessionProcessor;
use GardenManager\Identity\User\Infrastructure\Messaging\OutboxAuthenticationAudit;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * POST and PUT /v1/me/session: one audit event of the cell per login and none per renewal, in the outbox of
 * identity_test.
 */
#[CoversClass(SessionProcessor::class)]
#[CoversClass(OutboxAuthenticationAudit::class)]
#[CoversClass(RecordLoginCommandHandler::class)]
final class RecordedLoginTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    private KernelBrowser $client;
    private string $subject;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->subject = Uuid::v4()->toRfc4122();
    }

    public function testEachLoginIsOneAuditEventOfTheCellThatNamesTheUserByTheirPrincipalIdOnly(): void
    {
        $token = $this->token('Quince Example');

        $this->client->request('POST', '/v1/me/session', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_TRACEPARENT' => sprintf('00-%s-00f067aa0ba902b7-01', self::TRACE_ID)]);

        self::assertResponseStatusCodeSame(200);
        $user = self::principalIdOf($this->subject);
        $rows = $this->authentications();
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['tenant_id']);
        self::assertDoesNotMatchRegularExpression('/quince|@|127[.]0[.]0[.]1/i', $rows[0]['payload']);
        $event = json_decode($rows[0]['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 8) . '/contracts/events', OutboxAuthenticationAudit::TYPE)->assertProduced($event);
        self::assertSame('user:' . $user->toRfc4122(), $event->actor ?? null);
        self::assertIsString($event->traceparent ?? null);
        self::assertStringStartsWith('00-' . self::TRACE_ID . '-', $event->traceparent);
        self::assertEquals((object) ['action' => 'login', 'userId' => $user->toRfc4122()], $event->data ?? null);

        self::startSession($this->client, $token);
        self::assertCount(2, $this->authentications(), 'Another login that changes nothing of the record is an entry too.');
    }

    public function testARenewalStoresTheRecordAndRecordsNoLogin(): void
    {
        $stored = self::call($this->client, 'PUT', '/v1/me/session', $this->token('Quince Example'));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['principalId' => self::principalIdOf($this->subject)->toRfc4122(), 'displayName' => 'Quince Example', 'email' => 'quince@example.com'], $stored);

        $renamed = $this->token('Quince Renamed');
        self::assertSame('Quince Renamed', self::call($this->client, 'PUT', '/v1/me/session', $renamed)['displayName'] ?? null);
        self::assertSame('Quince Renamed', self::call($this->client, 'GET', '/v1/me', $renamed)['displayName'] ?? null);
        self::assertSame([], $this->authentications());
    }

    public function testALoginOfAKnownUserWhoseEventCannotBeWrittenFails(): void
    {
        $token = $this->token('Quince Example');
        self::startSession($this->client, $token);

        TenancyRows::withoutOutboxRows(function () use ($token): void {
            self::call($this->client, 'POST', '/v1/me/session', $token);
        });

        self::assertResponseStatusCodeSame(500);
        self::assertCount(1, $this->authentications());
    }

    public function testAServiceRecordsNoLogin(): void
    {
        $token = StubOidcProvider::accessToken($this->subject, ['aud' => 'service-audit', 'azp' => 'service-audit']);

        foreach (['POST', 'PUT'] as $method) {
            $problem = self::call($this->client, $method, '/v1/me/session', $token);

            self::assertSame([403, 'not-a-user'], [$this->client->getResponse()->getStatusCode(), $problem['type'] ?? null], $method);
        }
        self::assertSame([], $this->authentications());
    }

    private function token(string $name): string
    {
        return StubOidcProvider::accessToken($this->subject, ['name' => $name, 'email' => 'quince@example.com']);
    }

    /**
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    private function authentications(): array
    {
        return array_values(array_filter(TenancyRows::eventsOf(self::principalIdOf($this->subject)), static fn(array $row): bool => OutboxAuthenticationAudit::TYPE === $row['type']));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Http\Api;

use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Application\Command\RecordLogoutCommandHandler;
use GardenManager\Identity\User\Infrastructure\Http\Api\EndSessionProcessor;
use GardenManager\Identity\User\Infrastructure\Messaging\OutboxAuthenticationAudit;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * DELETE /v1/me/session: one audit event of the cell per logout, in the outbox of identity_test.
 */
#[CoversClass(EndSessionProcessor::class)]
#[CoversClass(OutboxAuthenticationAudit::class)]
#[CoversClass(RecordLogoutCommandHandler::class)]
final class EndSessionApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private KernelBrowser $client;
    private string $subject;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->subject = Uuid::v4()->toRfc4122();
    }

    public function testALogoutIsOneAuditEventOfTheCellThatNamesTheUserByTheirPrincipalIdOnly(): void
    {
        $token = StubOidcProvider::accessToken($this->subject, ['name' => 'Quince Example', 'email' => 'quince@example.com']);

        $this->client->request('DELETE', '/v1/me/session', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $user = self::principalIdOf($this->subject);
        $rows = TenancyRows::eventsOf($user);
        self::assertCount(1, $rows);
        self::assertSame([OutboxAuthenticationAudit::TYPE, null], [$rows[0]['type'], $rows[0]['tenant_id']]);
        self::assertDoesNotMatchRegularExpression('/quince|@/i', $rows[0]['payload']);
        $event = json_decode($rows[0]['payload'], flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        new EventContract(dirname(__DIR__, 8) . '/contracts/events', OutboxAuthenticationAudit::TYPE)->assertProduced($event);
        self::assertSame('user:' . $user->toRfc4122(), $event->actor ?? null);
        self::assertEquals((object) ['action' => 'logout', 'userId' => $user->toRfc4122()], $event->data ?? null);
    }

    public function testWithoutAnAccessTokenNothingIsRecorded(): void
    {
        $problem = self::call($this->client, 'DELETE', '/v1/me/session');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $problem['type'] ?? null);
        self::assertSame([], TenancyRows::eventsOf(self::principalIdOf($this->subject)));
    }
}

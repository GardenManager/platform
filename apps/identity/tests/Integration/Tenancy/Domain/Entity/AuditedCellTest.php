<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Entity;

use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Platform\Audit\AuditEmitter;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The organizations and the records of the users of identity, as the requests of the API write their changes to the
 * outbox of identity_test: one audit event of the cell per change, without a tenant, and no name or email address in any
 * outbox row.
 */
#[CoversClass(Organization::class)]
#[CoversClass(User::class)]
final class AuditedCellTest extends WebTestCase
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

    public function testCreatingAnOrganizationIsOneEntryOfTheCellWithItsNameMasked(): void
    {
        $token = $this->signIn('Quince Example', 'quince@example.com');
        $seen = count($this->recorded());

        $organization = self::createOrganization($this->client, $token, ['name' => 'Quince and Sons']);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($organization['id'] ?? null);
        self::assertIsString($organization['createdAt'] ?? null);
        self::assertEquals([(object) [
            'action' => 'create',
            'resourceType' => 'identity.organization',
            'resourceId' => Ulid::fromString($organization['id'])->toRfc4122(),
            'before' => new stdClass(),
            'after' => (object) ['name' => AuditEmitter::MASKED, 'createdAt' => $organization['createdAt'], 'personalPrincipalId' => null],
        ]], array_slice($this->recorded(), $seen));
    }

    public function testASignUpRecordsThePersonalOrganizationOnceAndWithoutTheEmailItIsNamedAfter(): void
    {
        $token = $this->signIn(null, 'quince@example.com');
        $seen = count($this->recorded());

        self::call($this->client, 'POST', '/v1/me/sign-up', $token);
        self::call($this->client, 'POST', '/v1/me/sign-up', $token);

        self::assertResponseStatusCodeSame(200);
        $recorded = array_slice($this->recorded(), $seen);
        self::assertCount(1, $recorded);
        self::assertSame(['create', 'identity.organization'], [$recorded[0]->action ?? null, $recorded[0]->resourceType ?? null]);
        self::assertInstanceOf(stdClass::class, $recorded[0]->after ?? null);
        self::assertSame([AuditEmitter::MASKED, self::principalIdOf($this->subject)->toRfc4122()], [$recorded[0]->after->name ?? null, $recorded[0]->after->personalPrincipalId ?? null]);
    }

    public function testEachChangeOfTheRecordOfAUserIsOneEntryOfTheCellWithItsPersonalFieldsMasked(): void
    {
        $this->signIn('Quince Example', null);
        $this->signIn('Quince Example', null);
        $this->signIn('Quince Renamed', 'quince@example.com');
        $this->signIn('Quince Renamed', 'quince@example.com');
        $this->signIn('Quince Renamed', 'renamed.quince@example.com');

        $recorded = $this->recorded();
        self::assertCount(3, $recorded, 'A login that changes nothing records nothing.');
        $resource = ['resourceType' => 'identity.user', 'resourceId' => self::principalIdOf($this->subject)->toRfc4122()];
        self::assertInstanceOf(stdClass::class, $recorded[0]->after ?? null);
        self::assertEquals([
            (object) ['action' => 'create', ...$resource, 'before' => new stdClass(), 'after' => (object) ['displayName' => AuditEmitter::MASKED, 'email' => null, 'createdAt' => $recorded[0]->after->createdAt ?? null]],
            (object) ['action' => 'update', ...$resource, 'before' => (object) ['displayName' => AuditEmitter::MASKED, 'email' => null], 'after' => (object) ['displayName' => AuditEmitter::MASKED, 'email' => AuditEmitter::MASKED]],
            (object) ['action' => 'update', ...$resource, 'before' => (object) ['email' => AuditEmitter::MASKED], 'after' => (object) ['email' => AuditEmitter::MASKED]],
        ], $recorded);
    }

    public function testALoginWhoseAuditEventCannotBeWrittenStoresNoRecordOfTheUser(): void
    {
        $token = StubOidcProvider::accessToken($this->subject, ['name' => 'Quince Example']);

        TenancyRows::withoutOutboxRows(function () use ($token): void {
            self::call($this->client, 'POST', '/v1/me/session', $token);
        });

        self::assertResponseStatusCodeSame(500);
        self::call($this->client, 'GET', '/v1/me', $token);
        self::assertResponseStatusCodeSame(404);
    }

    private function signIn(?string $name, ?string $email): string
    {
        $claims = array_filter(['name' => $name, 'email' => $email], is_string(...));
        $token = StubOidcProvider::accessToken($this->subject, $claims + ['email_verified' => null !== $email]);
        self::startSession($this->client, $token);

        return $token;
    }

    /**
     * The data of the data changes of the cell whose actor is the user, in their order, after checking that no event the
     * user caused names them.
     *
     * @return list<stdClass>
     */
    private function recorded(): array
    {
        $data = [];
        $actor = self::principalIdOf($this->subject);
        foreach (TenancyRows::eventsOf($actor) as $row) {
            self::assertDoesNotMatchRegularExpression('/quince|@/i', $row['payload'], $row['type']);
            if (AuditEmitter::CELL_TYPE !== $row['type']) {
                continue;
            }
            self::assertNull($row['tenant_id']);
            $event = json_decode($row['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $event);
            self::assertObjectNotHasProperty('tenant', $event);
            new EventContract(dirname(__DIR__, 7) . '/contracts/events', AuditEmitter::CELL_TYPE)->assertProduced($event);
            self::assertInstanceOf(stdClass::class, $event->data ?? null);
            $data[] = $event->data;
        }

        return $data;
    }
}

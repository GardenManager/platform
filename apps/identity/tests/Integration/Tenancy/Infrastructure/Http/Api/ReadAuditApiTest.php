<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\Read\AuditedRead;
use GardenManager\Platform\Messaging\Testing\RecordedBestEffort;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * What each read of a tenant tells the audit log: an owner reads their tenant, which has a group, a role and an
 * invitation.
 */
#[CoversNothing]
final class ReadAuditApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;
    private Ulid $tenant;
    private Ulid $group;
    private Ulid $role;
    private Ulid $invitation;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Alex Gardener', 'email' => 'alex@example.com']);
        $this->owner = AuthorizationTuples::principalOf($this->token);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, name: 'North plots');
        self::startSession($this->client, $this->token);
        $this->group = $this->created('groups', ['name' => 'Pruners']);
        $this->role = $this->created('roles', ['name' => 'Planner', 'permissions' => ['can_manage_groups']]);
        $this->invitation = $this->created('invitations', ['email' => 'jo@example.com']);
        $this->put(sprintf('groups/%s/members/%s', $this->group, $this->owner));
        $this->put(sprintf('roles/%s/groups/%s', $this->role, $this->group));
        $this->put(sprintf('roles/%s/members/%s', $this->role, $this->owner));
        RecordedBestEffort::clear();
    }

    public function testEverySensitiveReadIsOneEventOfTheOutboxAndNothingGoesToKafkaDirectly(): void
    {
        $owner = $this->owner->toRfc4122();
        $invitation = $this->invitation->toRfc4122();
        $reads = [
            'members' => ['identity.user', null, [], [$owner]],
            'members?search=alex%40example.com' => ['identity.user', null, ['search' => '[masked]'], [$owner]],
            'members?notInGroup=' . $this->group => ['identity.user', null, ['notInGroup' => (string) $this->group], []],
            'members?withoutRole=' . $this->role => ['identity.user', null, ['withoutRole' => (string) $this->role], []],
            'members/' . $owner => ['identity.user', $owner, [], [$owner]],
            'owners' => ['identity.user', null, [], [$owner]],
            'invitations?state=open' => ['identity.invitation', null, ['state' => 'open'], [$invitation]],
            'invitations/' . $this->invitation => ['identity.invitation', $invitation, [], [$invitation]],
            sprintf('groups/%s/members', $this->group) => ['identity.user', null, ['groupId' => (string) $this->group], [$owner]],
            sprintf('roles/%s/assignees', $this->role) => ['identity.role-assignment', null, ['roleId' => (string) $this->role], [$this->group->toRfc4122(), $owner]],
        ];
        foreach ($reads as $path => [$resourceType, $resourceId, $filter, $ids]) {
            $before = count($this->sensitiveReads());

            $this->get('/' . $path);

            $events = $this->sensitiveReads();
            self::assertCount($before + 1, $events, $path);
            self::assertRead('sensitive', $resourceType, $resourceId, $filter, $ids, $events[$before] ?? null, $path);
        }
        self::assertSame([], RecordedBestEffort::events());
        self::assertStringNotContainsString('alex@example.com', json_encode($this->sensitiveReads(), JSON_THROW_ON_ERROR));
    }

    public function testEveryStandardReadGoesToKafkaAndWritesNoOutboxRow(): void
    {
        $tenant = $this->tenant->toRfc4122();
        $group = $this->group->toRfc4122();
        $role = $this->role->toRfc4122();
        $reads = [
            '' => ['identity.tenant', $tenant, [], [$tenant]],
            '/groups' => ['identity.group', null, [], [$group]],
            '/groups?withoutRole=' . $this->role => ['identity.group', null, ['withoutRole' => (string) $this->role], []],
            '/groups/' . $this->group => ['identity.group', $group, [], [$group]],
            sprintf('/groups/%s/roles', $this->group) => ['identity.role', null, ['groupId' => (string) $this->group], [$role]],
            '/roles?unassignedToMember=' . $this->owner => ['identity.role', null, ['unassignedToMember' => $this->owner->toRfc4122()], []],
            '/roles/' . $this->role => ['identity.role', $role, [], [$role]],
        ];
        foreach ($reads as $path => [$resourceType, $resourceId, $filter, $ids]) {
            RecordedBestEffort::clear();

            $this->get($path);

            $events = RecordedBestEffort::events();
            self::assertCount(1, $events, $path);
            self::assertRead('standard', $resourceType, $resourceId, $filter, $ids, $events[0], $path);
            self::assertSame('user:' . $this->owner->toRfc4122(), $events[0]->actor ?? null);
        }
        self::assertSame([], $this->sensitiveReads());
    }

    public function testNeitherTheOwnDataOfTheCallerNorAReadThatFailsIsRecorded(): void
    {
        $this->get('/me/permissions');
        foreach (['/v1/me', '/v1/me/tenants', '/v1/permissions'] as $uri) {
            self::call($this->client, 'GET', $uri, $this->token);
            self::assertResponseStatusCodeSame(200, $uri);
        }
        self::call($this->client, 'GET', $this->uri('/members/' . Uuid::v4()), $this->token);
        self::assertResponseStatusCodeSame(404);
        self::call($this->client, 'GET', $this->uri('/groups/' . new Ulid()), $this->token);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->sensitiveReads());
        self::assertSame([], RecordedBestEffort::events());
    }

    /**
     * @param array<string, string> $filter
     * @param list<string>          $ids
     */
    private static function assertRead(string $tier, string $resourceType, ?string $resourceId, array $filter, array $ids, ?stdClass $event, string $path): void
    {
        $data = $event->data ?? null;
        self::assertInstanceOf(stdClass::class, $data, $path);
        self::assertSame([$tier, $resourceType, $resourceId], [$data->tier ?? null, $data->resourceType ?? null, $data->resourceId ?? null], $path);
        self::assertEquals((object) $filter, $data->filter ?? null, $path);
        self::assertSame(count($ids), $data->count ?? null, $path);
        self::assertSame($ids, $data->ids ?? null, $path);
    }

    /**
     * The reads of the owner in the outbox, oldest first.
     *
     * @return list<stdClass>
     */
    private function sensitiveReads(): array
    {
        $reads = [];
        foreach (TenancyRows::eventsOf($this->owner) as $event) {
            if (AuditedRead::TYPE === $event['type']) {
                self::assertSame($this->tenant->toRfc4122(), $event['tenant_id']);
                $read = json_decode($event['payload'], flags: JSON_THROW_ON_ERROR);
                self::assertInstanceOf(stdClass::class, $read);
                $reads[] = $read;
            }
        }

        return $reads;
    }

    private function get(string $path): void
    {
        self::call($this->client, 'GET', $this->uri($path), $this->token);
        self::assertResponseStatusCodeSame(200, $path);
    }

    private function put(string $path): void
    {
        self::call($this->client, 'PUT', $this->uri('/' . $path), $this->token);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function created(string $list, array $json): Ulid
    {
        $created = self::call($this->client, 'POST', $this->uri('/' . $list), $this->token, $json);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($created['id'] ?? null);

        return Ulid::fromString($created['id']);
    }

    private function uri(string $path): string
    {
        return sprintf('/v1/tenants/%s%s', $this->tenant, $path);
    }
}

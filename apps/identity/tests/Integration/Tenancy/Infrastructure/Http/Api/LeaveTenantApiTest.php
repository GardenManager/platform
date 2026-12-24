<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\LeaveTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\LeaveTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\LeaveTenantProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Members who leave a tenant themselves through the API, with their rows in identity_test and their tuples in the
 * OpenFGA of the test run.
 */
#[CoversClass(LeaveTenantCommandHandler::class)]
#[CoversClass(LeaveTenantProcessor::class)]
#[CoversClass(MembershipRemoval::class)]
final class LeaveTenantApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Uuid $owner;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$this->token, $this->owner] = $this->user();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, organizationId: StoredTenants::organization(self::getContainer(), $this->owner));
    }

    public function testAMemberWithoutAnyPermissionLeavesWithTheirGroupsRolesAndInvitationAndIsRefusedAtTheNextRequest(): void
    {
        [$sam, $samId] = $this->member('sam@example.com');
        [, $kimId] = $this->member();
        $group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $samId, $kimId);
        $role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Nothing yet', []);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $role, $samId);
        StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'sam@example.com', InvitationToken::generate());
        self::assertSame(['permissions' => ['can_view_tenant']], self::call($this->client, 'GET', $this->permissions(), $sam));

        self::assertSame([], self::call($this->client, 'DELETE', self::membership($this->tenant), $sam));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122(), $kimId->toRfc4122()], $this->members());
        self::assertSame([[$kimId->toRfc4122()], []], [TenancyRows::groupMembersOf((string) $group), TenancyRows::assigneesOf($role)]);
        self::assertSame(['revoked'], array_column(TenancyRows::invitationsOf($this->tenant), 'status'));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $samId->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
        $problem = self::call($this->client, 'GET', $this->permissions(), $sam);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame([], self::call($this->client, 'GET', '/v1/me/tenants', $sam)['items'] ?? null, 'The tenant is offered no more.');

        $this->assertProblem(404, 'membership-not-found', $sam, $this->tenant);
    }

    public function testTheAuditLogAndTheEventNameTheUserAsTheActorWhoLeft(): void
    {
        [$sam, $samId] = $this->member();

        self::call($this->client, 'DELETE', self::membership($this->tenant), $sam);

        self::assertResponseStatusCodeSame(204);
        $user = 'user:' . $samId->toRfc4122();
        $data = [];
        foreach (TenancyRows::eventsOf($samId, tenantId: $this->tenant) as $event) {
            $payload = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame([$user, (string) $this->tenant], [$payload['actor'] ?? null, $payload['tenant'] ?? null]);
            self::assertIsArray($payload['data'] ?? null);
            $data[] = [$event['type'], array_diff_key($payload['data'], ['resourceId' => true, 'before' => true, 'after' => true])];
        }
        self::assertSame([
            ['identity.membership.revoked.v1', ['userId' => $samId->toRfc4122(), 'role' => 'member', 'reason' => 'left']],
            ['audit.data.changed.v1', ['action' => 'delete', 'resourceType' => 'identity.membership']],
            ['audit.permission.changed.v1', ['change' => 'revoke', 'subject' => $user, 'relation' => 'member', 'object' => 'tenant:' . $this->tenant]],
        ], $data);
    }

    public function testNobodyEndsTheMembershipOfSomebodyElseWhateverTheRequestNames(): void
    {
        [$sam, $samId] = $this->member();
        [, $kimId] = $this->member();
        $kim = $kimId->toRfc4122();

        self::call($this->client, 'DELETE', self::membership($this->tenant) . '/' . $kim, $sam);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([$this->owner->toRfc4122(), $samId->toRfc4122(), $kim], $this->members());
        self::call($this->client, 'DELETE', self::membership($this->tenant) . '?userId=' . $kim, $sam, ['userId' => $kim]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122(), $kim], $this->members(), 'Only the caller left.');
    }

    public function testTheLastOwnerStaysAndNothingChanges(): void
    {
        $this->member();
        $state = fn(): array => [$this->members(), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant), TenancyRows::eventsOf($this->owner)];
        $before = $state();

        $this->assertProblem(409, 'tenant-last-owner', $this->token, $this->tenant);

        self::assertSame($before, $state());
    }

    public function testAnOwnerLeavesWhileAnotherOneStays(): void
    {
        [$sam, $samId] = $this->user();
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $samId);

        self::call($this->client, 'DELETE', self::membership($this->tenant), $sam);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], $this->members());
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $samId->toRfc4122(), 'owner', 'tenant:' . $this->tenant));
        $this->assertProblem(409, 'tenant-last-owner', $this->token, $this->tenant);
    }

    public function testAnAdminOfTheOrganizationLeavesTheMembershipAndKeepsTheTenant(): void
    {
        [$sam, $samId] = $this->member();
        StoredTenants::addOrganizationAdmin(self::getContainer(), $this->tenant, $samId);

        self::call($this->client, 'DELETE', self::membership($this->tenant), $sam);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], $this->members());
        self::assertSame(
            [['id' => (string) $this->tenant, 'name' => 'North plots', 'status' => 'active', 'access' => 'organization-admin']],
            self::call($this->client, 'GET', '/v1/me/tenants', $sam)['items'] ?? null,
        );
        $this->assertProblem(404, 'membership-not-found', $sam, $this->tenant);
        self::call($this->client, 'GET', $this->permissions(), $sam);
        self::assertResponseStatusCodeSame(200);
    }

    public function testATenantOfOthersInAnyStatusAnswersAsAnUnknownOne(): void
    {
        [$sam, $samId] = $this->user();
        $deleting = StoredTenants::create(self::getContainer(), TenantStatus::Deleting, $this->owner);

        foreach ([$this->tenant, $deleting, new Ulid()] as $tenant) {
            self::assertSame(
                sprintf('User %s is no member of tenant %s.', $samId->toRfc4122(), $tenant),
                $this->assertProblem(404, 'membership-not-found', $sam, $tenant)['detail'] ?? null,
            );
        }
        self::call($this->client, 'DELETE', '/v1/me/tenants/not-a-ulid', $sam);
        self::assertResponseStatusCodeSame(404);
        self::call($this->client, 'DELETE', self::membership($this->tenant));
        self::assertResponseStatusCodeSame(401);
    }

    public function testASuspendedTenantCanBeLeftAndOneThatIsBeingSetUpOrDeletedCannot(): void
    {
        [$sam, $samId] = $this->user();
        $statuses = [[TenantStatus::Provisioning, 409, 'tenant-provisioning'], [TenantStatus::Deleting, 410, 'tenant-deleting']];
        foreach ($statuses as [$status, $code, $type]) {
            $tenant = StoredTenants::create(self::getContainer(), $status, $this->owner);
            StoredTenants::addMember(self::getContainer(), $tenant, $samId);

            $this->assertProblem($code, $type, $sam, $tenant);
            self::assertCount(2, TenancyRows::membershipsOf($tenant->toRfc4122()));
        }
        $suspended = StoredTenants::create(self::getContainer(), TenantStatus::Suspended, $this->owner);
        StoredTenants::addMember(self::getContainer(), $suspended, $samId);

        self::call($this->client, 'DELETE', self::membership($suspended), $sam);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], array_column(TenancyRows::membershipsOf($suspended->toRfc4122()), 'user_id'));
    }

    public function testWhileOpenFgaDoesNotAnswerNobodyLeaves(): void
    {
        [$sam, $samId] = $this->member();
        $client = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        $this->client->disableReboot();
        $client->before = static fn(string $url): null => str_ends_with($url, '/write') ? throw new TransportException('No answer.') : null;

        $this->assertProblem(503, 'service-unavailable', $sam, $this->tenant);

        $client->before = null;
        self::assertSame([$this->owner->toRfc4122(), $samId->toRfc4122()], $this->members());
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $samId->toRfc4122(), 'can_view_tenant', 'tenant:' . $this->tenant));
    }

    public function testAServiceLeavesNothing(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(CommandBus::class, $commands);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        $context->enter($this->tenant);

        try {
            $transaction->run(fn() => $commands->dispatch(new LeaveTenantCommand(Principal::service('audit'), $this->tenant)));
            self::fail('A service left the tenant.');
        } catch (NotAUser $exception) {
            self::assertStringContainsString('service:audit is not a user', $exception->getMessage());
        }
        self::assertSame([$this->owner->toRfc4122()], $this->members());
    }

    /**
     * @return array<array-key, mixed>
     */
    private function assertProblem(int $status, string $type, string $token, Ulid $tenant): array
    {
        $problem = self::call($this->client, 'DELETE', self::membership($tenant), $token);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame($type, $problem['type'] ?? null);

        return $problem;
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the principal ids of the members in the order they joined
     */
    private function members(): array
    {
        return array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'user_id');
    }

    private static function membership(Ulid $tenant): string
    {
        return '/v1/me/tenants/' . $tenant;
    }

    private function permissions(): string
    {
        return sprintf('/v1/tenants/%s/me/permissions', $this->tenant);
    }

    /**
     * @return array{string, Uuid} the access token and the principal id of a user with a record
     */
    private function user(?string $email = null): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), null === $email ? [] : ['email' => $email]);
        self::startSession($this->client, $token);

        return [$token, AuthorizationTuples::principalOf($token)];
    }

    /**
     * @return array{string, Uuid}
     */
    private function member(?string $email = null): array
    {
        [$token, $principal] = $this->user($email);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }
}

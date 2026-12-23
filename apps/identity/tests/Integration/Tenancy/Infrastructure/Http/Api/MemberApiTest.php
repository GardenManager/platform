<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\InvitationRevocation;
use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Application\Query\ListTenantMembersQueryHandler;
use GardenManager\Identity\Tenancy\Application\TenantMembers;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Policy\OwnerRemovalPolicy;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MembersProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RemoveMemberProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members of a tenant removed and searched through the API, with their rows in identity_test and their tuples in the
 * OpenFGA of the test run.
 */
#[CoversClass(RemoveMemberCommandHandler::class)]
#[CoversClass(RemoveMemberProcessor::class)]
#[CoversClass(MembershipRemoval::class)]
#[CoversClass(InvitationRevocation::class)]
#[CoversClass(OwnerRemovalPolicy::class)]
#[CoversClass(MembersProvider::class)]
#[CoversClass(ListTenantMembersQueryHandler::class)]
#[CoversClass(TenantMembers::class)]
#[CoversClass(DoctrineMembershipRepository::class)]
final class MemberApiTest extends WebTestCase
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
        [$this->token, $this->owner] = $this->user('Jo Fields', 'jo@example.com');
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner, organizationId: StoredTenants::organization(self::getContainer(), $this->owner));
        self::startSession($this->client, $this->token);
    }

    public function testARemovedMemberLosesTheirGroupsAndRolesAndIsRefusedAtTheNextRequest(): void
    {
        [$sam, $samId] = $this->member('Sam Moss', 'sam@example.com');
        $group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $samId);
        $role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Log readers', [RolePermission::ViewAuditLog]);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $role, $samId);
        self::call($this->client, 'GET', $this->permissions(), $sam);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], self::call($this->client, 'DELETE', $this->members($samId), $this->token));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], $this->membersOf());
        self::assertSame([[], []], [TenancyRows::groupMembersOf((string) $group), TenancyRows::assigneesOf($role)]);
        $problem = self::call($this->client, 'GET', $this->permissions(), $sam);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('tenant-access-revoked', $problem['type'] ?? null);
        self::assertSame([], self::call($this->client, 'GET', '/v1/me/tenants', $sam)['items'] ?? null, 'The tenant is offered no more.');

        $problem = self::call($this->client, 'DELETE', $this->members($samId), $this->token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('membership-not-found', $problem['type'] ?? null);
    }

    public function testRemovingTheLastOwnerIsAProblemAndChangesNothing(): void
    {
        [$admin] = $this->organizationAdmin();
        $events = TenancyRows::eventsOf($this->owner);
        $before = [TenancyRows::membershipsOf($this->tenant->toRfc4122()), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant)];

        foreach ([$this->token, $admin] as $remover) {
            $problem = self::call($this->client, 'DELETE', $this->members($this->owner), $remover);

            self::assertResponseStatusCodeSame(409);
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
            self::assertSame(['tenant-last-owner', 'Last owner of the tenant', 409], [$problem['type'] ?? null, $problem['title'] ?? null, $problem['status'] ?? null]);
            self::assertSame($before, [TenancyRows::membershipsOf($this->tenant->toRfc4122()), TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant)]);
        }
        self::assertSame($events, TenancyRows::eventsOf($this->owner));
    }

    public function testWhoManagesTheMembersThroughARoleRemovesAMemberAndNoOwner(): void
    {
        [$manager, $managerId] = $this->manager();
        [, $samId] = $this->member();
        $coOwner = self::principalId();
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $coOwner);

        $problem = self::call($this->client, 'DELETE', $this->members($coOwner), $manager);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('owner-removal-not-allowed', $problem['type'] ?? null);
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $coOwner->toRfc4122(), 'owner', 'tenant:' . $this->tenant));
        self::call($this->client, 'DELETE', $this->members($samId), $manager);
        self::assertResponseStatusCodeSame(204);

        [$admin] = $this->organizationAdmin();
        self::call($this->client, 'DELETE', $this->members($coOwner), $admin);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122(), $managerId->toRfc4122()], $this->membersOf());
    }

    public function testAMemberWithoutThePermissionRemovesNobodyNotEvenThemselves(): void
    {
        [$sam, $samId] = $this->member();
        [, $kimId] = $this->member();

        foreach ([$samId, $kimId, $this->owner] as $user) {
            $problem = self::call($this->client, 'DELETE', $this->members($user), $sam);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('permission-denied', $problem['type'] ?? null);
        }
        self::assertCount(3, $this->membersOf());
    }

    public function testWhoManagesTheMembersMayRemoveThemselves(): void
    {
        [$manager, $managerId] = $this->manager();

        self::call($this->client, 'DELETE', $this->members($managerId), $manager);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], $this->membersOf());
        self::assertSame('tenant-access-revoked', self::call($this->client, 'GET', $this->members(), $manager)['type'] ?? null);
    }

    public function testAnAdminOfTheOrganizationKeepsTheTenantWithoutTheMembership(): void
    {
        [$admin, $adminId] = $this->organizationAdmin();
        StoredTenants::addMember(self::getContainer(), $this->tenant, $adminId);

        self::call($this->client, 'DELETE', $this->members($adminId), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([$this->owner->toRfc4122()], $this->membersOf());
        self::call($this->client, 'GET', $this->members(), $admin);
        self::assertResponseStatusCodeSame(200);
    }

    public function testARemovalRevokesTheOpenInvitationForTheAddressOfTheUserAndNoOther(): void
    {
        [$sam, $samId] = $this->member('Sam Moss', 'Sam@Example.com');
        [$kim] = $this->user('Kim Reed', 'kim@example.com');
        $elsewhere = StoredTenants::create(self::getContainer(), owner: $this->owner);
        [$theirs, $sent, $other] = array_map(InvitationToken::generate(...), range(1, 3));
        $revoked = StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'sam@example.com', $theirs);
        $kept = StoredTenants::addInvitation(self::getContainer(), $this->tenant, $samId, 'kim@example.com', $sent);
        StoredTenants::addInvitation(self::getContainer(), $elsewhere, $this->owner, 'sam@example.com', $other);

        self::call($this->client, 'DELETE', $this->members($samId), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(
            [[$revoked->toRfc4122(), 'revoked', null], [$kept->toRfc4122(), 'pending', 'kim@example.com']],
            array_map(static fn(array $invitation): array => [$invitation['id'], $invitation['status'], $invitation['email']], TenancyRows::invitationsOf($this->tenant)),
        );
        self::assertSame(['pending'], array_column(TenancyRows::invitationsOf($elsewhere), 'status'));
        self::assertContains('identity.invitation.revoked.v1', array_column(TenancyRows::eventsOf($this->owner), 'type'));
        self::assertSame('invitation-revoked', self::call($this->client, 'POST', '/v1/me/accept-invitation', $sam, ['token' => $theirs->reveal()])['type'] ?? null);
        self::assertSame(['tenantId' => (string) $this->tenant], self::call($this->client, 'POST', '/v1/me/accept-invitation', $kim, ['token' => $sent->reveal()]), 'What the removed user sent still admits.');
    }

    public function testTheRecordedAnswerOfTheRevokedInvitationForgetsItsAddress(): void
    {
        [, $samId] = $this->member('Sam Moss', 'sam@example.com');
        $key = Uuid::v4()->toRfc4122();
        $invite = fn(): array => self::call($this->client, 'POST', sprintf('/v1/tenants/%s/invitations', $this->tenant), $this->token, ['email' => 'sam@example.com'], ['Idempotency-Key' => $key]);
        self::assertSame('sam@example.com', $invite()['email'] ?? null);
        self::assertResponseStatusCodeSame(201);

        self::call($this->client, 'DELETE', $this->members($samId), $this->token);
        self::assertResponseStatusCodeSame(204);

        $replayed = $invite();
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertStringNotContainsString('sam@example.com', json_encode($replayed, JSON_THROW_ON_ERROR));
    }

    public function testARemovedMemberIsInvitedAgainAndComesBackWithoutTheirRoles(): void
    {
        [$sam, $samId] = $this->member('Sam Moss', 'sam@example.com');
        $role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Log readers', [RolePermission::ViewAuditLog]);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $role, $samId);
        self::call($this->client, 'DELETE', $this->members($samId), $this->token);
        self::assertResponseStatusCodeSame(204);
        $token = InvitationToken::generate();
        StoredTenants::addInvitation(self::getContainer(), $this->tenant, $this->owner, 'sam@example.com', $token);

        self::call($this->client, 'POST', '/v1/me/accept-invitation', $sam, ['token' => $token->reveal()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => ['can_view_tenant']], self::call($this->client, 'GET', $this->permissions(), $sam));
    }

    public function testTheSearchFindsAPartOfANameOrAnEmailInAnyCaseInItsTenantOnly(): void
    {
        [, $samId] = $this->member('Sam Moss', 'sam@example.com');
        [, $eloiseId] = $this->member('Éloïse Fields', 'garden.er@example.org');
        [, $percentId] = $this->member('100% Moss_y!', null);
        [, $namelessId] = $this->member();
        $stranger = self::principalId();
        StoredTenants::create(self::getContainer(), owner: $stranger);
        StoredTenants::storeUser(self::getContainer(), $stranger, 'Sam Stranger');

        foreach ([
            'sam' => [$samId],
            'MOSS' => [$samId, $percentId],
            ' sam moss ' => [$samId],
            'example.org' => [$eloiseId],
            'éLOÏSE' => [$eloiseId],
            'fields' => [$this->owner, $eloiseId],
            '%' => [$percentId],
            's_y' => [$percentId],
            'y!' => [$percentId],
            'sa_' => [],
            'stranger' => [],
            $namelessId->toRfc4122() => [],
        ] as $search => $found) {
            $page = self::call($this->client, 'GET', $this->members() . '?' . http_build_query(['search' => $search]), $this->token);
            self::assertResponseStatusCodeSame(200);
            self::assertIsArray($page['items'] ?? null);
            self::assertSame(array_map(static fn(Uuid $user): string => $user->toRfc4122(), $found), array_column($page['items'], 'userId'), $search);
            self::assertSame([null, null], [$page['next'] ?? null, $page['previous'] ?? null]);
        }
    }

    public function testTheSearchIgnoresTheCaseOfEveryLetterWhateverTheLocaleOfTheDatabase(): void
    {
        $eloise = $this->storedMember('Éloïse Fields');
        $url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        // The collation that a database with the locale C gives the column.
        $owner->executeStatement('ALTER TABLE app_user ALTER COLUMN display_name TYPE VARCHAR(255) COLLATE "C"');
        try {
            self::assertSame(' É', $owner->fetchOne("SELECT ' ' || LOWER(LEFT(display_name, 1)) FROM app_user WHERE principal_id = ?", [$eloise->toRfc4122()]), 'The column maps no letter outside ASCII.');
            foreach (['éloïse', 'ÉLOÏSE'] as $search) {
                $page = self::call($this->client, 'GET', $this->members() . '?' . http_build_query(['search' => $search]), $this->token);
                self::assertIsArray($page['items'] ?? null);
                self::assertSame([$eloise->toRfc4122()], array_column($page['items'], 'userId'), $search);
            }
        } finally {
            $owner->executeStatement('ALTER TABLE app_user ALTER COLUMN display_name TYPE VARCHAR(255) COLLATE "default"');
            $owner->close();
        }
    }

    public function testTheGroupsOfAMemberShowToWhoManagesMembersOrGroupsOnly(): void
    {
        [, $samId] = $this->member('Sam Moss', 'sam@example.com');
        $group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $samId);
        $groups = [['id' => (string) $group, 'name' => 'Pruners']];

        self::assertSame($groups, self::call($this->client, 'GET', $this->members($samId), $this->token)['groups'] ?? null);
        foreach (['can_manage_members' => $groups, 'can_manage_groups' => $groups, 'can_manage_roles' => null] as $permission => $shown) {
            [$manager] = $this->manager($permission);
            $member = self::call($this->client, 'GET', $this->members($samId), $manager);
            self::assertResponseStatusCodeSame(200);
            self::assertArrayHasKey('groups', $member);
            self::assertSame($shown, $member['groups'], $permission);
        }
    }

    public function testTheCursorsOfASearchListEveryMatchOnceInBothDirections(): void
    {
        $matches = [];
        for ($i = 0; $i < TenantMembers::PAGE_SIZE + 2; ++$i) {
            $matches[] = $this->storedMember(sprintf('Match %d', $i))->toRfc4122();
            if (0 === $i % 10) {
                $this->storedMember('Somebody else');
            }
        }
        $page = fn(?string $cursor = null): array => self::call($this->client, 'GET', $this->members() . '?' . http_build_query(array_filter(['search' => 'match', 'cursor' => $cursor], is_string(...))), $this->token);

        $first = $page();
        self::assertIsString($first['next'] ?? null);
        self::assertNull($first['previous'] ?? null);
        $second = $page($first['next']);
        self::assertIsString($second['previous'] ?? null);
        self::assertNull($second['next'] ?? null);

        self::assertIsArray($first['items'] ?? null);
        self::assertIsArray($second['items'] ?? null);
        self::assertSame($matches, [...array_column($first['items'], 'userId'), ...array_column($second['items'], 'userId')]);
        self::assertSame($first, $page($second['previous']));
    }

    public function testASearchThatCannotBeOneIsRefusedAtItsParameter(): void
    {
        foreach (['search=', 'search', 'search=%20', 'search=%00', 'search=a%0Ab', 'search=%FF', 'search=' . str_repeat('a', 321), 'search[]=sam'] as $malformed) {
            $problem = self::call($this->client, 'GET', $this->members() . '?' . $malformed, $this->token);

            self::assertResponseStatusCodeSame(422, $malformed);
            self::assertIsArray($problem['violations'] ?? null);
            self::assertStringStartsWith('search', implode(',', array_filter(array_column($problem['violations'], 'propertyPath'), is_string(...))), $malformed);
        }
        foreach (['notInGroup', 'withoutRole'] as $filter) {
            self::call($this->client, 'GET', $this->members() . sprintf('?search=sam&%s=%s', $filter, new Ulid()), $this->token);
            self::assertResponseStatusCodeSame(400, $filter);
        }
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the principal ids of the members in the order they joined
     */
    private function membersOf(): array
    {
        return array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'user_id');
    }

    private function members(?Uuid $member = null): string
    {
        return sprintf('/v1/tenants/%s/members', $this->tenant) . (null === $member ? '' : '/' . $member->toRfc4122());
    }

    private function permissions(): string
    {
        return sprintf('/v1/tenants/%s/me/permissions', $this->tenant);
    }

    /**
     * @return array{string, Uuid} the access token and the principal id of a user with a record
     */
    private function user(?string $name = null, ?string $email = null): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), array_filter(['name' => $name, 'email' => $email], is_string(...)));
        self::startSession($this->client, $token);

        return [$token, AuthorizationTuples::principalOf($token)];
    }

    /**
     * @return array{string, Uuid}
     */
    private function member(?string $name = null, ?string $email = null): array
    {
        [$token, $principal] = $this->user($name, $email);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }

    /**
     * @return array{string, Uuid} a member who holds the permission through a role
     */
    private function manager(string $permission = 'can_manage_members'): array
    {
        [$token, $principal] = $this->member();
        $role = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/roles', $this->tenant), $this->token, ['name' => $permission, 'permissions' => [$permission]])['id'] ?? null;
        self::assertIsString($role);
        self::call($this->client, 'PUT', sprintf('/v1/tenants/%s/roles/%s/members/%s', $this->tenant, $role, $principal->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);

        return [$token, $principal];
    }

    /**
     * @return array{string, Uuid} an admin of the organization of the tenant without a membership of it
     */
    private function organizationAdmin(): array
    {
        [$token, $principal] = $this->user();
        $organization = self::call($this->client, 'GET', '/v1/tenants/' . $this->tenant, $this->token)['organizationId'] ?? null;
        self::assertIsString($organization);
        self::call($this->client, 'PUT', sprintf('/v1/organizations/%s/admins/%s', $organization, $principal->toRfc4122()), $this->token);
        self::assertResponseStatusCodeSame(204);

        return [$token, $principal];
    }

    private function storedMember(string $name): Uuid
    {
        $member = self::principalId();
        StoredTenants::addMember(self::getContainer(), $this->tenant, $member);
        StoredTenants::storeUser(self::getContainer(), $member, $name);

        return $member;
    }

    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }
}

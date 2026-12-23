<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\ChangeGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\AddGroupMemberProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\ChangeGroupProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateGroupProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\DeleteGroupProcessor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupMembersProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupMembersResource;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupsProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\GroupsResource;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\IdCursor;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MembersProvider;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\MembersResource;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\RemoveGroupMemberProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The groups of a tenant through the API, with their rows in identity_test and their tuples in the OpenFGA of the test
 * run, and the members of the tenant they are chosen from.
 */
#[CoversClass(CreateGroupCommandHandler::class)]
#[CoversClass(ChangeGroupCommandHandler::class)]
#[CoversClass(DeleteGroupCommandHandler::class)]
#[CoversClass(AddGroupMemberCommandHandler::class)]
#[CoversClass(RemoveGroupMemberCommandHandler::class)]
#[CoversClass(CreateGroupProcessor::class)]
#[CoversClass(ChangeGroupProcessor::class)]
#[CoversClass(DeleteGroupProcessor::class)]
#[CoversClass(AddGroupMemberProcessor::class)]
#[CoversClass(RemoveGroupMemberProcessor::class)]
#[CoversClass(GroupProvider::class)]
#[CoversClass(GroupsProvider::class)]
#[CoversClass(GroupMembersProvider::class)]
#[CoversClass(MembersProvider::class)]
final class GroupApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private string $token;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Jo Fields', 'email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($this->client, $this->token);
        $this->tenant = $this->newTenant();
    }

    public function testCreatesAGroupThatIsReadAndListedWithItsTenantAsItsOnlyTuple(): void
    {
        $group = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => ' Pruners ', 'description' => " Prune the orchard.\nIn winter. "]);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($group['id'] ?? null);
        self::assertResponseHeaderSame('Location', $this->groupsUri($group['id']));
        self::assertSame(['id' => $group['id'], 'tenantId' => (string) $this->tenant, 'name' => 'Pruners', 'description' => "Prune the orchard.\nIn winter.", 'memberCount' => 0], $group);
        self::assertSame($group, self::call($this->client, 'GET', $this->groupsUri($group['id']), $this->token));
        self::assertSame(['items' => [$group], 'next' => null, 'previous' => null], self::call($this->client, 'GET', $this->groupsUri(), $this->token));
        self::assertSame([$this->ofTenant($group['id'])], $this->tuples($group['id']));
    }

    /**
     * @param array<string, mixed> $group
     * @param list<string>         $violations
     */
    #[TestWith([[], ['name']], 'no name')]
    #[TestWith([['name' => ' '], ['name']], 'a blank name')]
    #[TestWith([['name' => "\u{A0}\u{200B}"], ['name']], 'a name that shows nothing')]
    #[TestWith([['name' => "Prun\0ers"], ['name']], 'a name with a NUL')]
    #[TestWith([['name' => "Prun\ners"], ['name']], 'a name of two lines')]
    #[TestWith([['name' => 'Pruners', 'description' => "In\0winter"], ['description']], 'a description with a NUL')]
    public function testABadNameOrDescriptionIsAValidationProblem(array $group, array $violations): void
    {
        $kept = $this->createGroup('Waterers');

        $created = self::call($this->client, 'POST', $this->groupsUri(), $this->token, $group);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($violations, self::violationsOf($created));

        if ([] !== $group) {
            $changed = self::patch($this->client, $this->groupsUri($kept), $this->token, $group);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($violations, self::violationsOf($changed));
        }
        self::assertSame([['Waterers', '']], array_map(static fn(array $row): array => [$row['name'], $row['description']], TenancyRows::groupsOf($this->tenant)));
    }

    public function testATooLongNameOrDescriptionIsAValidationProblem(): void
    {
        $problem = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => str_repeat('n', 256), 'description' => str_repeat('d', 1001)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name', 'description'], self::violationsOf($problem));

        self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => str_repeat('é', 255), 'description' => str_repeat('é', 1000)]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testChangesTheNameAndTheDescriptionAndKeepsWhatThePatchLeavesOut(): void
    {
        $group = $this->createGroup('Pruners', 'In winter.');

        $renamed = self::patch($this->client, $this->groupsUri($group), $this->token, ['name' => 'Orchard']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['id' => $group, 'tenantId' => (string) $this->tenant, 'name' => 'Orchard', 'description' => 'In winter.', 'memberCount' => 0], $renamed);
        foreach ([[], ['name' => null, 'description' => null], ['name' => 'Orchard']] as $nothing) {
            self::assertSame($renamed, self::patch($this->client, $this->groupsUri($group), $this->token, $nothing, '"2"'));
            self::assertResponseStatusCodeSame(200);
        }
        self::assertSame(2, TenancyRows::groupsOf($this->tenant)[0]['version'] ?? null);

        self::assertSame('', self::patch($this->client, $this->groupsUri($group), $this->token, ['description' => ''], '"2"')['description'] ?? null, 'An empty description removes it.');
    }

    public function testAChangeNamesTheVersionThatWasReadAndMembersDoNotChangeIt(): void
    {
        self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => 'Pruners']);
        self::assertResponseHeaderSame('ETag', '"1"');
        $group = self::body($this->client)['id'] ?? null;
        self::assertIsString($group);
        self::call($this->client, 'PUT', $this->groupsUri($group) . '/members/' . AuthorizationTuples::principalOf($this->token)->toRfc4122(), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, self::call($this->client, 'GET', $this->groupsUri($group), $this->token)['memberCount'] ?? null);
        self::assertResponseHeaderSame('ETag', '"1"', 'A member who joins leaves the name and the description.');

        self::patch($this->client, $this->groupsUri($group), $this->token, ['name' => 'Orchard']);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"2"');
        foreach ([[null, 428, 'if-match-missing'], ['"1"', 412, 'version-stale']] as [$etag, $status, $type]) {
            $problem = self::patch($this->client, $this->groupsUri($group), $this->token, ['name' => 'Lost'], $etag);
            self::assertResponseStatusCodeSame($status);
            self::assertSame($type, $problem['type'] ?? null);
        }
        self::assertSame(['Orchard'], array_column(TenancyRows::groupsOf($this->tenant), 'name'));
    }

    public function testARepeatedCreationAnswersTheFirstGroupAndOneWithoutAKeyIsAProblem(): void
    {
        $key = ['Idempotency-Key' => Uuid::v4()->toRfc4122()];
        $created = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => 'Pruners'], $key);
        self::assertResponseStatusCodeSame(201);

        self::assertSame($created, self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => 'Pruners'], $key));
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        self::assertResponseHeaderSame('ETag', '"1"');
        self::assertSame('idempotency-key-reused', self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => 'Waterers'], $key)['type'] ?? null);
        self::assertSame('idempotency-key-missing', self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => 'Waterers'], ['Idempotency-Key' => null])['type'] ?? null);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['Pruners'], array_column(TenancyRows::groupsOf($this->tenant), 'name'));
    }

    public function testTwoGroupsOfATenantHaveNoNameInCommonAndThoseOfTwoTenantsMay(): void
    {
        $this->createGroup('Pruners');
        $waterers = $this->createGroup('Waterers');

        $created = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => ' Pruners ']);
        self::assertResponseStatusCodeSame(409);
        $renamed = self::patch($this->client, $this->groupsUri($waterers), $this->token, ['name' => 'Pruners']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['group-name-taken', 'group-name-taken'], [$created['type'] ?? null, $renamed['type'] ?? null]);

        $this->createGroup('pruners');
        $this->tenant = $this->newTenant();
        $this->createGroup('Pruners');
    }

    public function testAMemberOfTheTenantInAGroupIsATupleOfTheGroupAndTheTupleGoesWithIt(): void
    {
        $group = $this->createGroup('Pruners');
        [, $sam] = $this->member('Sam Moss', 'sam@example.com');
        [, $kim] = $this->member(null, null);
        $owner = AuthorizationTuples::principalOf($this->token);

        foreach ([$sam, $kim, $owner] as $user) {
            self::call($this->client, 'PUT', $this->members($group, $user), $this->token);
            self::assertResponseStatusCodeSame(204);
        }

        self::assertEqualsCanonicalizing([$this->ofTenant($group), $this->ofMember($group, $sam), $this->ofMember($group, $kim), $this->ofMember($group, $owner)], $this->tuples($group));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $sam->toRfc4122(), 'member', $this->object($group)));
        self::assertSame(3, self::call($this->client, 'GET', $this->groupsUri($group), $this->token)['memberCount'] ?? null);
        self::assertSame(['items' => [
            ['userId' => $sam->toRfc4122(), 'displayName' => 'Sam Moss', 'email' => 'sam@example.com', 'origin' => 'manual'],
            ['userId' => $kim->toRfc4122(), 'displayName' => null, 'email' => null, 'origin' => 'manual'],
            ['userId' => $owner->toRfc4122(), 'displayName' => 'Jo Fields', 'email' => 'jo@example.com', 'origin' => 'manual'],
        ], 'next' => null, 'previous' => null], self::call($this->client, 'GET', $this->members($group), $this->token));

        self::call($this->client, 'DELETE', $this->members($group, $sam), $this->token);
        self::assertResponseStatusCodeSame(204);
        self::assertEqualsCanonicalizing([$this->ofTenant($group), $this->ofMember($group, $kim), $this->ofMember($group, $owner)], $this->tuples($group));
        self::assertSame([$kim->toRfc4122(), $owner->toRfc4122()], TenancyRows::groupMembersOf($group));
        self::assertSame(2, TenancyRows::groupsOf($this->tenant)[0]['member_count'] ?? null);
        self::assertCount(3, TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'Who leaves a group stays a member of the tenant.');

        $problem = self::call($this->client, 'DELETE', $this->members($group, $sam), $this->token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('group-member-not-found', $problem['type'] ?? null);
    }

    public function testAddingAMemberAgainChangesNoRowAndWritesAMissingTupleAgain(): void
    {
        $group = $this->createGroup('Pruners');
        [, $sam] = $this->member();
        self::call($this->client, 'PUT', $this->members($group, $sam), $this->token);
        $rows = TenancyRows::groupsOf($this->tenant);
        $events = TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->token));
        AuthorizationTuples::removeGroupMember(self::getContainer(), $this->tenant, Ulid::fromString($group), $sam);

        self::call($this->client, 'PUT', $this->members($group, $sam), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame($rows, TenancyRows::groupsOf($this->tenant));
        self::assertCount(count($events), TenancyRows::eventsOf(AuthorizationTuples::principalOf($this->token)));
        self::assertContains($this->ofMember($group, $sam), $this->tuples($group));
    }

    public function testNobodyButAMemberOfTheTenantIsPutIntoAGroup(): void
    {
        $group = $this->createGroup('Pruners');
        $first = $this->tenant;
        $this->tenant = $this->newTenant();
        [, $elsewhere] = $this->member();
        $this->tenant = $first;
        $signedInOnce = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
        self::startSession($this->client, $signedInOnce);

        $details = [];
        foreach ([$elsewhere, AuthorizationTuples::principalOf($signedInOnce), Uuid::v5(Uuid::v4(), 'nobody')] as $stranger) {
            $problem = self::call($this->client, 'PUT', $this->members($group, $stranger), $this->token);
            self::assertResponseStatusCodeSame(404);
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
            self::assertSame('membership-not-found', $problem['type'] ?? null);
            self::assertIsString($problem['detail'] ?? null);
            $details[] = str_replace($stranger->toRfc4122(), '', $problem['detail']);
        }

        self::assertCount(1, array_unique($details), 'The answer does not tell who has a user record or is a member of another tenant.');
        self::assertSame([], TenancyRows::groupMembersOf($group));
        self::assertSame([$this->ofTenant($group)], $this->tuples($group));
    }

    public function testAGroupOfAnotherTenantIsNotFoundAndStaysAsItIs(): void
    {
        $group = $this->createGroup('Pruners');
        [, $sam] = $this->member();
        self::call($this->client, 'PUT', $this->members($group, $sam), $this->token);
        $before = [TenancyRows::groupsOf($this->tenant), $this->tuples($group)];
        $first = $this->tenant;
        $this->tenant = $this->newTenant();
        [, $kim] = $this->member();

        foreach ([
            fn(): array => self::call($this->client, 'GET', $this->groupsUri($group), $this->token),
            fn(): array => self::patch($this->client, $this->groupsUri($group), $this->token, ['name' => 'Taken over']),
            fn(): array => self::call($this->client, 'DELETE', $this->groupsUri($group) . '?confirm=true', $this->token),
            fn(): array => self::call($this->client, 'GET', $this->members($group), $this->token),
            fn(): array => self::call($this->client, 'PUT', $this->members($group, $kim), $this->token),
            fn(): array => self::call($this->client, 'DELETE', $this->members($group, $sam), $this->token),
            fn(): array => self::call($this->client, 'GET', $this->tenantMembers() . '?notInGroup=' . $group, $this->token),
        ] as $request) {
            self::assertSame('group-not-found', $request()['type'] ?? null);
            self::assertResponseStatusCodeSame(404);
        }

        $this->tenant = $first;
        self::assertSame($before, [TenancyRows::groupsOf($this->tenant), $this->tuples($group)]);
    }

    public function testDeletingAGroupWithMembersNeedsAConfirmationAndLeavesNoTuple(): void
    {
        $group = $this->createGroup('Pruners');
        foreach ([1, 2] as $_) {
            self::call($this->client, 'PUT', $this->members($group, $this->member()[1]), $this->token);
        }

        foreach (['', '?confirm=false'] as $unconfirmed) {
            $problem = self::call($this->client, 'DELETE', $this->groupsUri($group) . $unconfirmed, $this->token);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(['group-in-use', sprintf('Group %s has 2 member(s) and holds 0 role(s); confirm=true deletes it with its memberships and the assignments of its roles.', $group)], [$problem['type'] ?? null, $problem['detail'] ?? null]);
        }
        self::assertCount(3, $this->tuples($group));

        self::call($this->client, 'DELETE', $this->groupsUri($group) . '?confirm=true', $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([[], [], []], [$this->tuples($group), TenancyRows::groupsOf($this->tenant), TenancyRows::groupMembersOf($group)]);
        self::assertCount(3, TenancyRows::membershipsOf($this->tenant->toRfc4122()));
        self::call($this->client, 'GET', $this->groupsUri($group), $this->token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnEmptyGroupIsDeletedWithoutAConfirmation(): void
    {
        $group = $this->createGroup('Pruners');

        self::call($this->client, 'DELETE', $this->groupsUri($group) . '?confirm=yes', $this->token);
        self::assertResponseStatusCodeSame(422);
        self::call($this->client, 'DELETE', $this->groupsUri($group), $this->token);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->tuples($group));
    }

    public function testAGroupTakesInNoMoreThanItsLimit(): void
    {
        $group = $this->createGroup('Pruners');
        $this->countMembers($group, Group::MAX_MEMBERS - 1);
        [, $last] = $this->member();
        [, $tooMany] = $this->member();

        self::call($this->client, 'PUT', $this->members($group, $last), $this->token);
        self::assertResponseStatusCodeSame(204);
        $problem = self::call($this->client, 'PUT', $this->members($group, $tooMany), $this->token);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('group-full', $problem['type'] ?? null);
        self::assertSame([$last->toRfc4122()], TenancyRows::groupMembersOf($group));
        self::call($this->client, 'PUT', $this->members($group, $last), $this->token);
        self::assertResponseStatusCodeSame(204, 'Who is in a full group already may be added again.');
    }

    public function testAMemberWithoutThePermissionNeitherReadsNorChangesTheGroups(): void
    {
        $group = $this->createGroup('Pruners');
        [$member, $sam] = $this->member();
        self::call($this->client, 'PUT', $this->members($group, $sam), $this->token);
        $before = [TenancyRows::groupsOf($this->tenant), $this->tuples($group)];

        foreach ([
            fn(): array => self::call($this->client, 'GET', $this->groupsUri(), $member),
            fn(): array => self::call($this->client, 'GET', $this->groupsUri($group), $member),
            fn(): array => self::call($this->client, 'POST', $this->groupsUri(), $member, ['name' => 'Intruders']),
            fn(): array => self::patch($this->client, $this->groupsUri($group), $member, ['name' => 'Intruders']),
            fn(): array => self::call($this->client, 'DELETE', $this->groupsUri($group) . '?confirm=true', $member),
            fn(): array => self::call($this->client, 'GET', $this->members($group), $member),
            fn(): array => self::call($this->client, 'PUT', $this->members($group, $sam), $member),
            fn(): array => self::call($this->client, 'DELETE', $this->members($group, $sam), $member),
            fn(): array => self::call($this->client, 'GET', $this->tenantMembers(), $member),
            fn(): array => self::call($this->client, 'GET', $this->tenantMembers() . '?notInGroup=' . $group, $member),
        ] as $request) {
            self::assertSame('permission-denied', $request()['type'] ?? null);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame($before, [TenancyRows::groupsOf($this->tenant), $this->tuples($group)]);
    }

    public function testTheMembersOfTheTenantAreListedForWhoManagesMembersGroupsOrRoles(): void
    {
        [$manager, $managerId] = $this->member('Sam Moss', 'sam@example.com');
        $members = [
            ['userId' => AuthorizationTuples::principalOf($this->token)->toRfc4122(), 'displayName' => 'Jo Fields', 'email' => 'jo@example.com', 'role' => 'owner'],
            ['userId' => $managerId->toRfc4122(), 'displayName' => 'Sam Moss', 'email' => 'sam@example.com', 'role' => 'member'],
        ];
        self::assertSame(['items' => $members, 'next' => null, 'previous' => null], self::call($this->client, 'GET', $this->tenantMembers(), $this->token));
        self::assertResponseStatusCodeSame(200);
        $group = $this->createGroup('Pruners');

        foreach (['can_manage_members', 'can_manage_groups', 'can_manage_roles'] as $permission) {
            $role = $this->createRole($permission);
            AuthorizationTuples::assignee(self::getContainer(), $this->tenant, $role, $managerId);
            self::assertSame($members, self::call($this->client, 'GET', $this->tenantMembers(), $manager)['items'] ?? null, $permission);
            self::assertResponseStatusCodeSame(200);
            self::call($this->client, 'GET', $this->tenantMembers() . '?notInGroup=' . $group, $manager);
            self::assertResponseStatusCodeSame('can_manage_groups' === $permission ? 200 : 403, 'Who is in a group shows only to who manages groups.');
            self::call($this->client, 'DELETE', sprintf('/v1/tenants/%s/roles/%s?confirm=true', $this->tenant, $role), $this->token);
            self::assertResponseStatusCodeSame(204);
        }
        self::call($this->client, 'GET', $this->tenantMembers(), $manager);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheMembersThatAreNotInAGroupAreItsCandidates(): void
    {
        $group = $this->createGroup('Pruners');
        $other = $this->createGroup('Waterers');
        $owner = AuthorizationTuples::principalOf($this->token);
        [, $sam] = $this->member();
        [, $kim] = $this->member();
        self::call($this->client, 'PUT', $this->members($group, $sam), $this->token);
        self::call($this->client, 'PUT', $this->members($other, $kim), $this->token);

        self::assertSame([$owner->toRfc4122(), $kim->toRfc4122()], $this->usersOf($this->tenantMembers() . '?notInGroup=' . $group));
        self::assertSame([$owner->toRfc4122(), $sam->toRfc4122()], $this->usersOf($this->tenantMembers() . '?notInGroup=' . $other));
        foreach (['notInGroup=pruners', 'notInGroup=', 'notInGroup', 'notInGroup=0', 'notInGroup=' . strtolower($group), 'notInGroup[]=' . $group] as $malformed) {
            $problem = self::call($this->client, 'GET', $this->tenantMembers() . '?' . $malformed, $this->token);
            self::assertResponseStatusCodeSame(422, $malformed);
            self::assertStringStartsWith('notInGroup', implode(',', array_filter(self::violationsOf($problem), is_string(...))));
        }
    }

    public function testACursorOfAnotherListIsRefused(): void
    {
        $group = $this->createGroup('Pruners');
        $id = Ulid::fromString($group);
        self::assertSame([], self::call($this->client, 'GET', $this->groupsUri() . '?cursor=' . IdCursor::after(GroupsResource::LIST, $id), $this->token)['items'] ?? null);

        foreach ([
            $this->groupsUri() . '?cursor=' . IdCursor::after(GroupMembersResource::LIST, $id),
            $this->members($group) . '?cursor=' . IdCursor::after(MembersResource::LIST, $id),
            $this->tenantMembers() . '?cursor=' . IdCursor::after(GroupMembersResource::LIST, $id),
            $this->groupsUri() . '?cursor=nonsense',
        ] as $list) {
            self::assertSame('cursor-invalid', self::call($this->client, 'GET', $list, $this->token)['type'] ?? null);
            self::assertResponseStatusCodeSame(400);
        }
    }

    private function newTenant(): Ulid
    {
        $organization = self::createOrganization($this->client, $this->token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($this->client, $this->token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);

        return Ulid::fromString($tenant['id']);
    }

    private function createGroup(string $name, string $description = ''): string
    {
        $group = self::call($this->client, 'POST', $this->groupsUri(), $this->token, ['name' => $name, 'description' => $description]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($group['id'] ?? null);

        return $group['id'];
    }

    private function createRole(string $permission): Ulid
    {
        $role = self::call($this->client, 'POST', sprintf('/v1/tenants/%s/roles', $this->tenant), $this->token, ['name' => $permission, 'permissions' => [$permission]]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($role['id'] ?? null);

        return Ulid::fromString($role['id']);
    }

    /**
     * @return array{string, Uuid} the access token of a new plain member of the tenant and its principal id
     */
    private function member(?string $name = null, ?string $email = null): array
    {
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), array_filter(['name' => $name, 'email' => $email], is_string(...)));
        $principal = AuthorizationTuples::principalOf($token);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $principal);
        self::startSession($this->client, $token);

        return [$token, $principal];
    }

    /**
     * Makes the group count that many members, without the rows of them.
     */
    private function countMembers(string $group, int $members): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(Connection::class, $connection);
        $context->reset();
        $context->enter($this->tenant);
        try {
            self::assertSame(1, $transaction->run(static fn(): int|string => $connection->update('tenant_group', ['member_count' => $members], ['id' => Ulid::fromString($group)->toRfc4122()])));
        } finally {
            $context->reset();
        }
    }

    /**
     * @param array<array-key, mixed> $problem
     *
     * @return array<array-key, mixed>
     */
    private static function violationsOf(array $problem): array
    {
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);

        return array_column($problem['violations'], 'propertyPath');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function usersOf(string $list): array
    {
        $items = self::call($this->client, 'GET', $list, $this->token)['items'] ?? null;
        self::assertIsArray($items);

        return array_column($items, 'userId');
    }

    private function groupsUri(?string $group = null): string
    {
        return sprintf('/v1/tenants/%s/groups', $this->tenant) . (null === $group ? '' : '/' . $group);
    }

    private function members(string $group, ?Uuid $user = null): string
    {
        return $this->groupsUri($group) . '/members' . (null === $user ? '' : '/' . $user->toRfc4122());
    }

    private function tenantMembers(): string
    {
        return sprintf('/v1/tenants/%s/members', $this->tenant);
    }

    private function object(string $group): string
    {
        return sprintf('group:%s/%s', $this->tenant, $group);
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    private function tuples(string $group): array
    {
        return TupleReads::of(self::getContainer(), $this->object($group));
    }

    private function ofTenant(string $group): string
    {
        return sprintf('%s#tenant@tenant:%s', $this->object($group), $this->tenant);
    }

    private function ofMember(string $group, Uuid $user): string
    {
        return sprintf('%s#member@user:%s', $this->object($group), $user->toRfc4122());
    }
}

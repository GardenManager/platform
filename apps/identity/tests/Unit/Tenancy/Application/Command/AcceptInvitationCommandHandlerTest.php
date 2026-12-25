<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\Command\AcceptInvitationCommand;
use GardenManager\Identity\Tenancy\Application\Command\AcceptInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryInvitationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryMembershipRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedInvitationAnswers;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedPermissionAudit;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Identity\Tests\Fixture\User\InMemoryUserRepository;
use GardenManager\Identity\Tests\Fixture\User\UserQueries;
use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AcceptInvitationCommandHandler::class)]
final class AcceptInvitationCommandHandlerTest extends TestCase
{
    private MockClock $clock;
    private InMemoryTenantRepository $tenants;
    private InMemoryInvitationRepository $invitations;
    private InMemoryMembershipRepository $memberships;
    private InMemoryUserRepository $users;
    private RecordedTenancyEvents $events;
    private RecordedInvitationAnswers $answers;
    private RecordedTenancyAccess $access;
    private RecordedPermissionAudit $audit;
    private Tenant $tenant;
    private InvitationToken $token;
    private Invitation $invitation;
    private Uuid $userId;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22T10:00:00Z');
        $this->tenants = new InMemoryTenantRepository();
        $this->invitations = new InMemoryInvitationRepository();
        $this->memberships = new InMemoryMembershipRepository();
        $this->users = new InMemoryUserRepository();
        $this->events = new RecordedTenancyEvents();
        $this->answers = new RecordedInvitationAnswers();
        $this->access = new RecordedTenancyAccess();
        $this->audit = new RecordedPermissionAudit();
        $now = $this->clock->now();
        $this->tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->tenants->add($this->tenant);
        $this->token = InvitationToken::generate();
        $this->invitation = Invitation::create($this->tenant, Invitation::newId(), Uuid::v7(), 'jo@example.com', $this->token, $now);
        $this->invitations->add($this->invitation);
        $this->userId = Uuid::v4();
        $this->users->provision($this->userId, 'Kim Example', 'kim@example.net');
    }

    public function testMakesThePrincipalAMemberUsesTheInvitationUpAndReportsRecordsAndGrantsTheMembership(): void
    {
        $this->clock->modify('+1 day');

        $this->accept($this->token);

        $membership = $this->memberships->all()[0] ?? self::fail('No membership was added.');
        self::assertSame([$this->userId->toRfc4122(), MembershipRole::Member], [$membership->userId()->toRfc4122(), $membership->role()]);
        self::assertEquals($this->clock->now(), $membership->createdAt());
        self::assertSame([InvitationStatus::Accepted, null], [$this->invitation->status(), $this->invitation->email()]);
        self::assertSame([(string) $this->invitation->id()], $this->answers->erased());
        self::assertSame([['membership.created', (string) $membership->id()], ['invitation.accepted', (string) $this->invitation->id()]], $this->events->recorded());
        $tuple = sprintf('tenant:%s#member@user:%s', $this->tenant->tenantId(), $this->userId->toRfc4122());
        self::assertSame([['grant', $tuple]], $this->audit->recorded());
        self::assertSame([$tuple], $this->access->granted());
    }

    public function testAMemberUsesNothingUp(): void
    {
        $this->memberships->add(Membership::member($this->tenant, Membership::newId(), $this->userId, $this->clock->now()));

        self::assertSame('already-member', $this->refusal($this->token));
        self::assertCount(1, $this->memberships->all());
        self::assertSame(InvitationStatus::Pending, $this->invitation->status());
    }

    public function testATokenThatWasReplacedOrIsOutOfTimeOrAUserWithoutARecordCreatesNothing(): void
    {
        $this->userId = Uuid::v4();
        self::assertSame('user-not-found', $this->refusal($this->token));
        $this->users->provision($this->userId, null, null);
        self::assertSame('invitation-not-found', $this->refusal(InvitationToken::generate()));
        $this->clock->modify('+7 days');
        self::assertSame('invitation-expired', $this->refusal($this->token));

        self::assertSame([], $this->memberships->all());
    }

    private function refusal(InvitationToken $token): ?string
    {
        try {
            $this->accept($token);
        } catch (ProblemException $problem) {
            self::assertSame([[], [], []], [$this->events->recorded(), $this->audit->recorded(), $this->access->granted()]);

            return $problem->type();
        }

        return null;
    }

    private function accept(InvitationToken $token): void
    {
        $handler = new AcceptInvitationCommandHandler($this->tenants, $this->invitations, $this->memberships, UserQueries::of($this->users), $this->events, $this->answers, $this->access, $this->audit, $this->clock);

        $handler(new AcceptInvitationCommand(Principal::user($this->userId), $this->tenant->tenantId(), $token->hash()));
    }
}

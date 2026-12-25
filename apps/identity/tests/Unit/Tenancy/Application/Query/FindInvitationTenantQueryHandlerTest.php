<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Query;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Query\FindInvitationTenantQuery;
use GardenManager\Identity\Tenancy\Application\Query\FindInvitationTenantQueryHandler;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryInvitationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(FindInvitationTenantQueryHandler::class)]
#[CoversClass(InvitationReference::class)]
#[CoversClass(InvitationNotFound::class)]
#[CoversClass(InvitationExpired::class)]
#[CoversClass(InvitationRevoked::class)]
#[CoversClass(InvitationAlreadyAccepted::class)]
final class FindInvitationTenantQueryHandlerTest extends TestCase
{
    private MockClock $clock;
    private InvitationToken $token;
    private Invitation $invitation;
    private FindInvitationTenantQueryHandler $handler;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22T10:00:00Z');
        $now = $this->clock->now();
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', $now);
        $this->token = InvitationToken::generate();
        $this->invitation = Invitation::create($tenant, Invitation::newId(), Uuid::v7(), 'jo@example.com', $this->token, $now);
        $invitations = new InMemoryInvitationRepository();
        $invitations->add($this->invitation);
        $this->handler = new FindInvitationTenantQueryHandler($invitations, $this->clock);
    }

    public function testTheTokenFindsTheTenantOfItsInvitationUntilItExpires(): void
    {
        $this->clock->modify('+7 days -1 second');

        self::assertTrue($this->invitation->tenantId()->equals($this->find($this->token)));

        $this->clock->modify('+1 second');

        self::assertSame(['invitation-expired', 410], $this->refusal($this->token));
    }

    public function testAnotherTokenAndOneThatWasReplacedFindNothing(): void
    {
        self::assertSame(['invitation-not-found', 404], $this->refusal(InvitationToken::generate()));

        $this->invitation->resend(InvitationToken::generate(), $this->clock->now());

        self::assertSame(['invitation-not-found', 404], $this->refusal($this->token));
    }

    public function testAClosedInvitationTellsHowItWasClosedAlsoOnceItsLifetimeEnded(): void
    {
        $accepted = clone $this->invitation;
        $invitations = new InMemoryInvitationRepository();
        $invitations->add($accepted);
        $accepted->accept(new DateTimeImmutable('2026-12-23T10:00:00Z'));
        $this->invitation->revoke($this->clock->now());
        $this->clock->modify('+30 days');

        self::assertSame(['invitation-revoked', 410], $this->refusal($this->token));
        $this->handler = new FindInvitationTenantQueryHandler($invitations, $this->clock);
        self::assertSame(['invitation-already-accepted', 410], $this->refusal($this->token));
    }

    /**
     * @return array{string, int}|null
     */
    private function refusal(InvitationToken $token): ?array
    {
        try {
            $this->find($token);
        } catch (ProblemException $problem) {
            self::assertStringNotContainsString($token->reveal(), $problem->getMessage() . json_encode($problem->context(), JSON_THROW_ON_ERROR));

            return [$problem->type(), $problem->status()];
        }

        return null;
    }

    private function find(InvitationToken $token): Ulid
    {
        return ($this->handler)(new FindInvitationTenantQuery(Principal::user(Uuid::v4()), $token->hash()));
    }
}

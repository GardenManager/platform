<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationClosed;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Api\Exception\ProblemException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Invitation::class)]
#[CoversClass(InvitationToken::class)]
#[CoversClass(InvitationClosed::class)]
final class InvitationTest extends TestCase
{
    private DateTimeImmutable $now;
    private InvitationToken $token;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-22T10:00:00Z');
        $this->token = InvitationToken::generate();
    }

    public function testANewInvitationIsOpenForSevenDaysAndKeepsOnlyTheHashOfItsToken(): void
    {
        $invitation = $this->invitation();

        self::assertSame(InvitationStatus::Pending, $invitation->status());
        self::assertSame('jo@example.com', $invitation->email());
        self::assertEquals(new DateTimeImmutable('2026-12-29T10:00:00Z'), $invitation->expiresAt());
        self::assertSame(hash('sha256', $this->token->reveal()), $invitation->tokenHash());
        self::assertSame(1, $invitation->version());
    }

    public function testATokenHas256RandomBitsAndShowsOnlyItsHash(): void
    {
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $this->token->reveal());
        self::assertNotSame($this->token->reveal(), InvitationToken::generate()->reveal());
        self::assertSame($this->token->hash(), InvitationToken::presented($this->token->reveal())->hash());
        self::assertStringNotContainsString($this->token->reveal(), print_r($this->token, true));
    }

    public function testSendingAgainReplacesTheTokenAndStartsTheLifetimeAgainAlsoOnceItExpired(): void
    {
        $invitation = $this->invitation();
        $token = InvitationToken::generate();

        $invitation->resend($token, new DateTimeImmutable('2027-01-15T10:00:00Z'));

        self::assertSame($token->hash(), $invitation->tokenHash());
        self::assertEquals(new DateTimeImmutable('2027-01-22T10:00:00Z'), $invitation->expiresAt());
        self::assertSame(InvitationStatus::Pending, $invitation->status());
        self::assertSame(2, $invitation->version());
        self::assertEquals($this->now, $invitation->createdAt());
        self::assertEquals(new DateTimeImmutable('2027-01-15T10:00:00Z'), $invitation->updatedAt());
    }

    #[TestWith(['revoke', InvitationStatus::Revoked])]
    #[TestWith(['accept', InvitationStatus::Accepted])]
    public function testClosingErasesTheAddressAndNothingOpensTheInvitationAgain(string $close, InvitationStatus $status): void
    {
        $invitation = $this->invitation();

        'revoke' === $close ? $invitation->revoke($this->now) : $invitation->accept($this->now);

        self::assertSame([$status, null, 2], [$invitation->status(), $invitation->email(), $invitation->version()]);
        self::assertSame($this->token->hash(), $invitation->tokenHash(), 'The link still finds the invitation, to tell what became of it.');
        foreach ([
            fn() => $invitation->resend(InvitationToken::generate(), $this->now),
            fn() => $invitation->revoke($this->now),
        ] as $change) {
            try {
                $change();
                self::fail('A closed invitation changed.');
            } catch (InvitationClosed $problem) {
                self::assertSame(['invitation-closed', 409, $status->value], [$problem->type(), $problem->status(), $problem->context()['status'] ?? null]);
            }
        }
        try {
            $invitation->accept($this->now);
            self::fail('A closed invitation was accepted.');
        } catch (ProblemException $problem) {
            self::assertSame('accept' === $close ? 'invitation-already-accepted' : 'invitation-revoked', $problem->type());
        }
        self::assertSame(2, $invitation->version());
    }

    public function testAnInvitationIsAcceptedUntilItExpires(): void
    {
        $invitation = $this->invitation();
        $invitation->assertAcceptable($this->now->modify('+7 days -1 second'));

        try {
            $invitation->accept($this->now->modify('+7 days'));
            self::fail('An expired invitation was accepted.');
        } catch (InvitationExpired) {
            self::assertSame([InvitationStatus::Pending, 'jo@example.com', 1], [$invitation->status(), $invitation->email(), $invitation->version()]);
        }
    }

    private function invitation(): Invitation
    {
        $tenant = Tenants::active(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $this->now), 'North plots', $this->now);

        return Invitation::create($tenant, Invitation::newId(), Uuid::v7(), ' Jo@Example.com ', $this->token, $this->now);
    }
}

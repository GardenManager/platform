<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineInvitationRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The row-level security, the constraints and the lookup function of the invitation table, through the tenant connection
 * of the app role. Tenants A and B have an open invitation each for one address.
 */
#[CoversClass(DoctrineInvitationRepository::class)]
final class InvitationRowLevelSecurityTest extends KernelTestCase
{
    private const string EMAIL = 'jo@example.com';

    private Uuid $inviter;
    private Ulid $tenantA;
    private Ulid $tenantB;
    private InvitationToken $tokenA;
    private InvitationToken $tokenB;
    private Ulid $invitationA;
    private Ulid $invitationB;

    protected function setUp(): void
    {
        $this->inviter = Uuid::v5(Uuid::v4(), 'inviter');
        $this->tenantA = StoredTenants::create(self::getContainer(), owner: $this->inviter);
        $this->tenantB = StoredTenants::create(self::getContainer(), owner: $this->inviter);
        [$this->tokenA, $this->tokenB] = [InvitationToken::generate(), InvitationToken::generate()];
        $this->invitationA = StoredTenants::addInvitation(self::getContainer(), $this->tenantA, $this->inviter, self::EMAIL, $this->tokenA);
        $this->invitationB = StoredTenants::addInvitation(self::getContainer(), $this->tenantB, $this->inviter, self::EMAIL, $this->tokenB);
    }

    public function testInsideATenantOnlyItsInvitationsAreVisibleAndOutsideEveryTenantNone(): void
    {
        self::assertSame([$this->invitationA->toRfc4122()], $this->visible($this->tenantA));
        self::assertSame([$this->invitationB->toRfc4122()], $this->visible($this->tenantB));
        self::assertSame([], $this->visible(null));
    }

    public function testInsideATenantAnInvitationOfAnotherTenantIsNeitherInsertedChangedNorDeleted(): void
    {
        $id = ['id' => $this->invitationB->toRfc4122()];

        foreach ([$this->tenantA, null] as $tenant) {
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->update('invitation', ['token_hash' => $this->tokenA->hash()], $id)));
            self::assertSame(0, $this->inTenant($tenant, fn(): int|string => $this->connection()->delete('invitation', $id)));
            self::assertSame('42501', $this->sqlStateOf(fn(): int|string => $this->inTenant($tenant, fn(): int|string => $this->insert($this->tenantB, 'sam@example.com', 'pending'))));
        }
    }

    public function testATenantHasOneOpenInvitationPerAddressAndAnyNumberOfClosedOnes(): void
    {
        self::assertSame('23505', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, self::EMAIL, 'pending'))));

        $this->inTenant($this->tenantA, function (): void {
            $this->insert($this->tenantA, null, 'revoked');
            $this->insert($this->tenantA, null, 'revoked');
        });
        self::assertCount(3, $this->visible($this->tenantA));
    }

    #[TestWith([null, 'pending'], 'an open invitation without an address')]
    #[TestWith([self::EMAIL, 'revoked'], 'a revoked invitation with an address')]
    #[TestWith([self::EMAIL, 'accepted'], 'an accepted invitation with an address')]
    #[TestWith([null, 'expired'], 'a status that is none')]
    public function testOnlyAnOpenInvitationHasAnAddress(?string $email, string $status): void
    {
        self::assertSame('23514', $this->sqlStateOf(fn(): int|string => $this->inTenant($this->tenantA, fn(): int|string => $this->insert($this->tenantA, $email, $status))));
    }

    public function testTheLookupFindsOneInvitationByTheExactHashOfItsTokenFromOutsideItsTenant(): void
    {
        $found = $this->inTenant(null, fn() => $this->invitations()->findByTokenHash($this->tokenB->hash()));

        self::assertNotNull($found);
        self::assertSame([(string) $this->tenantB, (string) $this->invitationB, InvitationStatus::Pending], [(string) $found->tenantId, (string) $found->invitationId, $found->status]);
        self::assertGreaterThan(new DateTimeImmutable('+6 days'), $found->expiresAt);
        self::assertSame((string) $this->invitationB, (string) $this->inTenant($this->tenantA, fn() => $this->invitations()->findByTokenHash($this->tokenB->hash()))?->invitationId);
    }

    public function testTheLookupListsNothing(): void
    {
        $hash = $this->tokenA->hash();
        $lookups = ['', '%', '_', '.*', substr($hash, 0, 63), $hash . ' ', strtoupper($hash), $this->tokenA->reveal(), InvitationToken::generate()->hash(), "' OR true --"];

        foreach ($lookups as $lookup) {
            self::assertNull($this->inTenant(null, fn() => $this->invitations()->findByTokenHash($lookup)), $lookup);
        }
        self::assertSame([], $this->inTenant(null, fn(): array => $this->connection()->fetchAllAssociative('SELECT * FROM invitation_by_token_hash(NULL)')));
        self::assertSame(['tenant_id', 'id', 'status', 'expires_at'], $this->inTenant(null, fn(): array => array_keys($this->connection()->fetchAllAssociative('SELECT * FROM invitation_by_token_hash(?)', [$hash])[0] ?? [])), 'Neither the address nor the hash is shown.');
    }

    public function testOnlyTheAppRoleCallsTheLookupAndOnlyItsOwnerReadsPastTheTenants(): void
    {
        self::assertSame(
            ['identity_owner', true, '{"search_path=pg_catalog, pg_temp"}', true, false],
            $this->inTenant(null, fn(): array|false => $this->connection()->fetchNumeric(<<<'SQL'
                SELECT pg_get_userbyid(proowner)::text, prosecdef, proconfig::text,
                    has_function_privilege('identity_app', oid, 'EXECUTE'), has_function_privilege('identity_system', oid, 'EXECUTE')
                FROM pg_proc WHERE proname = 'invitation_by_token_hash'
                SQL)),
        );
        self::assertSame(
            [['tenant_isolation', 'ALL', '{public}'], ['token_lookup', 'SELECT', '{identity_owner}']],
            $this->inTenant(null, fn(): array => $this->connection()->fetchAllNumeric("SELECT policyname, cmd, roles::text FROM pg_policies WHERE tablename = 'invitation' ORDER BY policyname")),
        );
    }

    public function testTheRepositoryFindsTheInvitationsOfItsTenantOnly(): void
    {
        $id = static fn(?Invitation $invitation): ?string => null === $invitation ? null : (string) $invitation->id();
        $second = StoredTenants::addInvitation(self::getContainer(), $this->tenantA, $this->inviter, 'sam@example.com', InvitationToken::generate());

        self::assertSame(
            [(string) $this->invitationA, null, (string) $this->invitationA, (string) $this->invitationA, null, (string) $this->invitationA, null, (string) $this->invitationA, null],
            $this->inTenant($this->tenantA, fn(): array => array_map($id, [
                $this->invitations()->find($this->tenantA, $this->invitationA),
                $this->invitations()->find($this->tenantA, $this->invitationB),
                $this->invitations()->findForUpdate($this->tenantA, $this->invitationA),
                $this->invitations()->findOpenFor($this->tenantA, self::EMAIL),
                $this->invitations()->findOpenFor($this->tenantA, 'nobody@example.com'),
                $this->invitations()->findByToken($this->tenantA, $this->tokenA->hash()),
                $this->invitations()->findByToken($this->tenantA, $this->tokenB->hash()),
                $this->invitations()->findByTokenForUpdate($this->tenantA, $this->tokenA->hash()),
                $this->invitations()->findByTokenForUpdate($this->tenantA, $this->tokenB->hash()),
            ])),
        );
        self::assertSame(
            [[(string) $second, (string) $this->invitationA], [(string) $this->invitationA], [(string) $this->invitationA, (string) $second], [(string) $second, (string) $this->invitationA], [], []],
            $this->inTenant($this->tenantA, fn(): array => array_map(static fn(array $page): array => array_map($id, $page), [
                $this->invitations()->newestOlderThan($this->tenantA, null, 5),
                $this->invitations()->newestOlderThan($this->tenantA, $second, 5),
                $this->invitations()->oldestNewerThan($this->tenantA, Ulid::fromString('00000000000000000000000000'), 5),
                $this->invitations()->newestOlderThan($this->tenantA, null, 5, InvitationState::Open),
                $this->invitations()->newestOlderThan($this->tenantA, null, 5, InvitationState::Closed),
                $this->invitations()->newestOlderThan($this->tenantB, null, 5),
            ])),
        );
    }

    private function insert(Ulid $tenantId, ?string $email, string $status): int|string
    {
        return $this->connection()->insert('invitation', [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => Invitation::newId()->toRfc4122(),
            'inviter_id' => $this->inviter->toRfc4122(),
            'email' => $email,
            'token_hash' => InvitationToken::generate()->hash(),
            'status' => $status,
            'expires_at' => '2026-12-29 09:00:00+00',
            'version' => 1,
            'created_at' => '2026-12-22 09:00:00+00',
            'updated_at' => '2026-12-22 09:00:00+00',
        ]);
    }

    /**
     * @return list<string> the visible invitations in the order of their ids
     */
    private function visible(?Ulid $tenantId): array
    {
        /** @var list<string> */
        return $this->inTenant($tenantId, fn(): array => $this->connection()->createQueryBuilder()->select('id')->from('invitation')->orderBy('id')->fetchFirstColumn());
    }

    /**
     * @param callable(): mixed $work
     */
    private function sqlStateOf(callable $work): ?string
    {
        try {
            $work();
        } catch (DriverException $failure) {
            return $failure->getSQLState();
        }

        return null;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenantId, callable $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenantId) {
            $context->enter($tenantId);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function invitations(): InvitationRepository
    {
        $invitations = self::getContainer()->get(InvitationRepository::class);
        self::assertInstanceOf(InvitationRepository::class, $invitations);

        return $invitations;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}

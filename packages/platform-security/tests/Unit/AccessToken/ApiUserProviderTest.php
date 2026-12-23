<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\AccessToken;

use GardenManager\Platform\Security\AccessToken\ApiUser;
use GardenManager\Platform\Security\AccessToken\ApiUserProvider;
use GardenManager\Platform\Security\PrincipalIdFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(ApiUserProvider::class)]
#[CoversClass(ApiUser::class)]
final class ApiUserProviderTest extends TestCase
{
    private const string CELL_NAMESPACE = '9c1f4f5e-6a0b-4f0e-8d2a-3b7c5e1d9a42';
    private const string SUBJECT = '0ddad972-3f5b-4f6a-9b9e-1a2b3c4d5e6f';
    /** UUIDv5 of SUBJECT in CELL_NAMESPACE, computed with Python's uuid.uuid5(). */
    private const string PRINCIPAL_ID = '7e37d964-a50f-52ea-bd6d-b359bd5b4559';

    public function testTheUserIsThePrincipalOfTheSubject(): void
    {
        $user = $this->provider()->loadUserByIdentifier(self::SUBJECT, ['sub' => self::SUBJECT]);

        self::assertSame(self::PRINCIPAL_ID, $user->principalId->toRfc4122());
        self::assertSame(self::PRINCIPAL_ID, $user->getUserIdentifier());
        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testKeepsTheClaimsThatAreStrings(): void
    {
        $user = $this->provider()->loadUserByIdentifier(self::SUBJECT, [
            'name' => '  Alice Example ',
            'email' => 'alice@example.com',
            'nickname' => '   ',
            'email_verified' => false,
            'groups' => ['gm-users'],
            7 => 'not a claim name',
        ]);

        self::assertSame('Alice Example', $user->stringClaim('name'));
        self::assertSame('alice@example.com', $user->stringClaim('email'));
        self::assertNull($user->stringClaim('nickname'));
        self::assertNull($user->stringClaim('email_verified'));
        self::assertNull($user->stringClaim('groups'));
        self::assertNull($user->stringClaim('7'));
        self::assertNull($user->stringClaim('preferred_username'));
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string>|null    $values
     */
    #[TestWith([[], []])]
    #[TestWith([['groups' => null], []])]
    #[TestWith([['groups' => []], []])]
    #[TestWith([['groups' => ' pruners '], ['pruners']])]
    #[TestWith([['groups' => ' '], []])]
    #[TestWith([['groups' => ['pruners', ' ', 7, ['nested'], null, ' waterers']], ['pruners', 'waterers']])]
    #[TestWith([['groups' => 7], null])]
    #[TestWith([['groups' => true], null])]
    #[TestWith([['groups' => ['pruners' => true]], null])]
    #[TestWith([['_claim_names' => ['groups' => 'src1'], '_claim_sources' => ['src1' => ['endpoint' => 'https://directory.test/groups']]], null])]
    #[TestWith([['_claim_names' => ['roles' => 'src1']], []])]
    #[TestWith([['groups' => ['pruners'], '_claim_names' => ['groups' => 'src1']], ['pruners']])]
    public function testReadsAClaimThatIsATextOrAListUnlessTheTokenDoesNotTellIt(array $claims, ?array $values): void
    {
        self::assertSame($values, $this->provider()->loadUserByIdentifier(self::SUBJECT, $claims)->listClaim('groups'));
    }

    public function testAClaimIsTrueOnlyAsTheJsonTrue(): void
    {
        $user = $this->provider()->loadUserByIdentifier(self::SUBJECT, [
            'email_verified' => true,
            'phone_number_verified' => 'true',
            'verified' => 1,
        ]);

        self::assertTrue($user->claimIsTrue('email_verified'));
        self::assertFalse($user->claimIsTrue('phone_number_verified'));
        self::assertFalse($user->claimIsTrue('verified'));
        self::assertFalse($user->claimIsTrue('missing'));
        self::assertFalse($this->provider()->loadUserByIdentifier(self::SUBJECT, ['email_verified' => false])->claimIsTrue('email_verified'));
    }

    public function testRefreshingReturnsTheSameUser(): void
    {
        $user = $this->provider()->loadUserByIdentifier(self::SUBJECT);

        self::assertSame($user, $this->provider()->refreshUser($user));
        self::assertTrue($this->provider()->supportsClass(ApiUser::class));
        self::assertFalse($this->provider()->supportsClass(InMemoryUser::class));
    }

    public function testDoesNotRefreshAnotherUser(): void
    {
        $this->expectException(UnsupportedUserException::class);

        $this->provider()->refreshUser(new InMemoryUser('alice', null));
    }

    private function provider(): ApiUserProvider
    {
        return new ApiUserProvider(new PrincipalIdFactory(self::CELL_NAMESPACE));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\Security;

use GardenManager\Platform\Security\PrincipalIdFactory;
use GardenManager\Web\Authentication\Infrastructure\Security\OidcUserProvider;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(OidcUserProvider::class)]
#[CoversClass(WebUser::class)]
final class OidcUserProviderTest extends TestCase
{
    private const string CELL_NAMESPACE = '984f62ea-27aa-4ccb-b0cd-2d08b7f2213c';
    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    /** UUIDv5 of SUBJECT in CELL_NAMESPACE, computed with Python's uuid.uuid5(). */
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private OidcUserProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new OidcUserProvider(new PrincipalIdFactory(self::CELL_NAMESPACE));
    }

    public function testTheUserCarriesThePrincipalIdOfTheSubject(): void
    {
        $user = $this->provider->loadUserByIdentifier(self::SUBJECT, ['sub' => self::SUBJECT, 'name' => 'Alice Example']);

        self::assertSame(self::PRINCIPAL_ID, $user->principalId);
        self::assertSame(self::PRINCIPAL_ID, $user->getUserIdentifier());
        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function claims(): iterable
    {
        yield 'the name' => [['name' => ' Alice Example ', 'preferred_username' => 'alice'], 'Alice Example'];
        yield 'the username without a name' => [['preferred_username' => 'alice'], 'alice'];
        yield 'the username with a blank name' => [['name' => ' ', 'preferred_username' => 'alice'], 'alice'];
        yield 'the principal id without either' => [['name' => 42], self::PRINCIPAL_ID];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('claims')]
    public function testTheDisplayNameIs(array $claims, string $displayName): void
    {
        self::assertSame($displayName, $this->provider->loadUserByIdentifier(self::SUBJECT, $claims)->displayName);
    }

    public function testRefreshingKeepsTheUserOfTheSession(): void
    {
        $user = new WebUser(self::PRINCIPAL_ID, 'Alice Example');

        self::assertSame($user, $this->provider->refreshUser($user));
        self::assertTrue($this->provider->supportsClass(WebUser::class));
        self::assertFalse($this->provider->supportsClass(InMemoryUser::class));
    }

    public function testRefusesToRefreshAnotherKindOfUser(): void
    {
        $this->expectException(UnsupportedUserException::class);
        $this->provider->refreshUser(new InMemoryUser('alice', null));
    }
}

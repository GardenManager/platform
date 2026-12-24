<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\AuthenticatedPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AuthenticatedPrincipal::class)]
final class AuthenticatedPrincipalTest extends TestCase
{
    public function testThePrincipalIsTheUserWhoseIdTheTokenNames(): void
    {
        $id = '7e37d964-a50f-52ea-bd6d-b359bd5b4559';

        $principal = new AuthenticatedPrincipal($this->storage($id))->get();

        self::assertTrue(Principal::user(Uuid::fromString($id))->equals($principal));
    }

    public function testThePrincipalIsTheServiceThatTheTokenNames(): void
    {
        self::assertTrue(Principal::service('audit')->equals(new AuthenticatedPrincipal($this->storage('service:audit'))->get()));
    }

    public function testARequestWithoutATokenIsUnauthenticated(): void
    {
        $this->expectException(Unauthenticated::class);

        new AuthenticatedPrincipal(new TokenStorage())->get();
    }

    public function testAUserWhoseIdentifierIsNotAPrincipalIdIsAMistake(): void
    {
        $this->expectException(LogicException::class);

        new AuthenticatedPrincipal($this->storage('alice'))->get();
    }

    private function storage(string $identifier): TokenStorage
    {
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser($identifier, null), 'api'));

        return $storage;
    }
}

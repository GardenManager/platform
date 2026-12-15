<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\Http;

use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Security\PrincipalIdFactory;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A user of the stub provider with an access token, as the principal that the token authenticates, and the
 * permissions the test grants it on a tenant in the permission checker of the test environment.
 */
final readonly class TestUser
{
    private function __construct(
        public string $accessToken,
        public Principal $principal,
    ) {}

    public static function create(): self
    {
        $subject = Uuid::v4()->toRfc4122();
        $cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        Assert::assertIsString($cellNamespace, 'CELL_NAMESPACE is set in .env.test.');

        return new self(StubOidcProvider::accessToken($subject), Principal::user(new PrincipalIdFactory($cellNamespace)->fromSubject($subject)));
    }

    /**
     * Grants $permission on the tenant to the principal for as long as the kernel of $container runs.
     */
    public static function allow(ContainerInterface $container, Principal $principal, string $permission, Ulid $tenantId): void
    {
        $checker = $container->get(InMemoryPermissionChecker::class);
        Assert::assertInstanceOf(InMemoryPermissionChecker::class, $checker);
        $checker->grant($principal, $permission, new ObjectReference('tenant', $tenantId));
    }
}

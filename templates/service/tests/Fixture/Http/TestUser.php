<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Http;

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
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
 * memberships the test gives it in the OpenFGA store of the test run.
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
     * A new user who is a member of the tenant, which the membership gate requires of every request in it.
     */
    public static function memberOf(ContainerInterface $container, Ulid $tenantId): self
    {
        return self::holding($container, 'member', $tenantId);
    }

    /**
     * A new user who owns the tenant and so holds every permission on it.
     */
    public static function ownerOf(ContainerInterface $container, Ulid $tenantId): self
    {
        return self::holding($container, 'owner', $tenantId);
    }

    private static function holding(ContainerInterface $container, string $relation, Ulid $tenantId): self
    {
        $user = self::create();
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write([new TupleKey((string) $user->principal, $relation, (string) new ObjectReference('tenant', $tenantId))]);

        return $user;
    }
}

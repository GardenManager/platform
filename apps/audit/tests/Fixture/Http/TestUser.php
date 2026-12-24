<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\Http;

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
 * memberships and permissions the test grants it on a tenant in the OpenFGA store of the test run.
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
     * Makes the principal a member of the tenant, which the membership gate requires of every request in it.
     */
    public static function member(ContainerInterface $container, Principal $principal, Ulid $tenantId): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write([new TupleKey((string) $principal, 'member', (string) new ObjectReference('tenant', $tenantId))]);
    }

    /**
     * Makes the principal an admin of an organization of its own that owns the tenant, without a membership of it.
     */
    public static function organizationAdmin(ContainerInterface $container, Principal $principal, Ulid $tenantId): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $organization = (string) new ObjectReference('organization', new Ulid());
        $client->write([
            new TupleKey($organization, 'organization', (string) new ObjectReference('tenant', $tenantId)),
            new TupleKey((string) $principal, 'admin', $organization),
        ]);
    }

    /**
     * Makes the principal the operator of the cell of the tests.
     */
    public static function operator(ContainerInterface $container, Principal $principal): void
    {
        $client = $container->get(OpenFgaClient::class);
        $cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        Assert::assertIsString($cellNamespace);
        $client->write([new TupleKey((string) $principal, 'operator', 'cell:' . $cellNamespace)]);
    }

    /**
     * Grants $permission on the tenant to the principal through a role of the tenant of its own, as the model of
     * contracts/authz grants a permission that a role may hold, such as can_view_audit_log.
     */
    public static function allow(ContainerInterface $container, Principal $principal, string $permission, Ulid $tenantId): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $role = sprintf('role:%s/%s', $tenantId, new Ulid());
        $client->write([
            new TupleKey((string) $principal, 'assignee', $role),
            new TupleKey($role . '#assignee', $permission, (string) new ObjectReference('tenant', $tenantId)),
        ]);
    }
}

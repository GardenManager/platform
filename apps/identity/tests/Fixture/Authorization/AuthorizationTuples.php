<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Authorization;

use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Security\PrincipalIdFactory;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Writes the tuples of the model of contracts/authz that a test needs to the store of the test run, through the
 * client of the kernel, for rows that the test stored without a command of identity, which would have written them.
 */
final class AuthorizationTuples
{
    public static function owner(ContainerInterface $container, Ulid $tenantId, Uuid $principalId): void
    {
        self::write($container, self::tuple(Principal::user($principalId), 'owner', 'tenant', $tenantId));
    }

    public static function member(ContainerInterface $container, Ulid $tenantId, Uuid $principalId): void
    {
        self::write($container, self::tuple(Principal::user($principalId), 'member', 'tenant', $tenantId));
    }

    public static function organizationAdmin(ContainerInterface $container, Ulid $organizationId, Uuid $principalId): void
    {
        self::write($container, self::tuple(Principal::user($principalId), 'admin', 'organization', $organizationId));
    }

    /**
     * Makes the user the operator of the cell of the tests; a test that does so takes it back.
     *
     * @return Uuid the namespace of the cell
     */
    public static function operator(ContainerInterface $container, Uuid $principalId): Uuid
    {
        $cell = self::cell();
        self::write($container, new TupleKey((string) Principal::user($principalId), 'operator', (string) new ObjectReference('cell', $cell)));

        return $cell;
    }

    public static function removeOperator(ContainerInterface $container, Uuid $principalId): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write(deletes: [new TupleKey((string) Principal::user($principalId), 'operator', (string) new ObjectReference('cell', self::cell()))]);
    }

    public static function tenantOf(ContainerInterface $container, Ulid $tenantId, Ulid $organizationId): void
    {
        self::write($container, new TupleKey((string) new ObjectReference('organization', $organizationId), 'organization', (string) new ObjectReference('tenant', $tenantId)));
    }

    /**
     * Assigns a role of the tenant to a user, or to the members of a group of the tenant.
     */
    public static function assignee(ContainerInterface $container, Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): void
    {
        $user = $assignee instanceof Ulid ? sprintf('group:%s/%s#member', $tenantId, $assignee) : (string) Principal::user($assignee);
        self::write($container, new TupleKey($user, 'assignee', sprintf('role:%s/%s', $tenantId, $roleId)));
    }

    public static function rolePermission(ContainerInterface $container, Ulid $tenantId, Ulid $roleId, RolePermission $permission): void
    {
        self::write($container, new TupleKey(sprintf('role:%s/%s#assignee', $tenantId, $roleId), $permission->value, (string) new ObjectReference('tenant', $tenantId)));
    }

    /**
     * Deletes the tuple of a member of a group, as a write that failed leaves it missing.
     */
    public static function removeGroupMember(ContainerInterface $container, Ulid $tenantId, Ulid $groupId, Uuid $principalId): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write(deletes: [new TupleKey((string) Principal::user($principalId), 'member', sprintf('group:%s/%s', $tenantId, $groupId))]);
    }

    /**
     * The principal id of the subject of an access token of the stub provider.
     */
    public static function principalOf(string $accessToken): Uuid
    {
        $claims = base64_decode(strtr(explode('.', $accessToken)[1] ?? '', '-_', '+/'), true);
        $payload = false === $claims ? null : json_decode($claims, true);
        $subject = is_array($payload) ? $payload['sub'] ?? null : null;
        $cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        Assert::assertIsString($subject, 'The access token names a subject.');
        Assert::assertIsString($cellNamespace, 'CELL_NAMESPACE is set in .env.test.');

        return new PrincipalIdFactory($cellNamespace)->fromSubject($subject);
    }

    private static function cell(): Uuid
    {
        $namespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        Assert::assertIsString($namespace, 'CELL_NAMESPACE is set in .env.test.');

        return Uuid::fromString($namespace);
    }

    private static function tuple(Principal $principal, string $relation, string $type, Ulid $id): TupleKey
    {
        return new TupleKey((string) $principal, $relation, (string) new ObjectReference($type, $id));
    }

    private static function write(ContainerInterface $container, TupleKey $tuple): void
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);
        $client->write([$tuple]);
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Stores a tenant of its own organization, or of an organization that organization() stored, in the status a test asks
 * for, with the owner membership of a user when one is named, committed in the tenant's own transaction with the audit
 * events of a command of the service test, and the tuples of OpenFGA that make that user its owner and the organization
 * its organization.
 */
final class StoredTenants
{
    public static function create(ContainerInterface $container, TenantStatus $status = TenantStatus::Active, ?Uuid $owner = null, string $name = 'North plots', ?Ulid $organizationId = null): Ulid
    {
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(TenantContext::class, $context);
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $now = new DateTimeImmutable();
        $organization = null === $organizationId ? Organization::create(Organization::newId(), 'Riverside Allotments', $now) : self::organizationOf($container, $organizationId);
        $tenant = Tenant::provision(Tenant::newId(), $organization, $name, $now);
        if (TenantStatus::Active === $status || TenantStatus::Suspended === $status) {
            $tenant->activate($now);
        }
        if (TenantStatus::Suspended === $status) {
            $tenant->suspend($now);
        }
        if (TenantStatus::Deleting === $status) {
            $tenant->startDeletion($now);
        }

        if (null !== $owner) {
            self::storeUser($container, $owner);
        }

        $context->reset();
        if (null === $organizationId) {
            // An organization belongs to the cell, so its audit event is written outside every tenant.
            $transaction->run(static fn() => CommandFlush::run($container, static fn() => $entityManager->persist($organization)));
        }
        $context->enter($tenant->tenantId());
        try {
            $transaction->run(static fn() => CommandFlush::run($container, static function () use ($entityManager, $tenant, $owner, $now): void {
                $entityManager->persist($tenant);
                if (null !== $owner) {
                    $entityManager->persist(Membership::owner($tenant, Membership::newId(), $owner, $now));
                }
            }));
        } finally {
            $entityManager->clear();
            $context->reset();
        }
        if (null !== $owner) {
            AuthorizationTuples::owner($container, $tenant->tenantId(), $owner);
        }
        if (null !== $organizationId) {
            AuthorizationTuples::tenantOf($container, $tenant->tenantId(), $organizationId);
        }

        return $tenant->tenantId();
    }

    /**
     * Stores an organization without a tenant, with the user as its first admin, and the tuple of OpenFGA that makes
     * the user its admin.
     */
    public static function organization(ContainerInterface $container, Uuid $admin, string $name = 'Parks Department'): Ulid
    {
        $transaction = $container->get(TenantTransaction::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::storeUser($container, $admin);

        $now = new DateTimeImmutable();
        $organization = Organization::create(Organization::newId(), $name, $now);
        try {
            $transaction->run(static fn() => CommandFlush::run($container, static function () use ($entityManager, $organization, $admin, $now): void {
                $entityManager->persist($organization);
                $entityManager->persist(OrganizationAdmin::first($organization, OrganizationAdmin::newId(), $admin, $now));
            }));
        } finally {
            $entityManager->clear();
        }
        AuthorizationTuples::organizationAdmin($container, $organization->id(), $admin);

        return $organization->id();
    }

    /**
     * Makes the user an admin of the organization of the tenant, with the tuple of OpenFGA.
     */
    public static function addOrganizationAdmin(ContainerInterface $container, Ulid $tenantId, Uuid $admin): void
    {
        self::storeUser($container, $admin);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $granted = self::persistIn($container, $tenantId, static function (Tenant $tenant, DateTimeImmutable $now) use ($entityManager, $admin): OrganizationAdmin {
            $organization = $entityManager->find(Organization::class, $tenant->organizationId());
            Assert::assertInstanceOf(Organization::class, $organization);

            return OrganizationAdmin::granted($organization, OrganizationAdmin::newId(), $admin, $now);
        });
        AuthorizationTuples::organizationAdmin($container, $granted->organizationId(), $admin);
    }

    /**
     * Adds an owner membership of the user to the tenant, committed in the tenant's own transaction with the audit
     * events of a command of the service test, and the tuple of OpenFGA that makes the user its owner.
     */
    public static function addOwner(ContainerInterface $container, Ulid $tenantId, Uuid $owner): void
    {
        self::addMembership($container, $tenantId, $owner, Membership::owner(...));
        AuthorizationTuples::owner($container, $tenantId, $owner);
    }

    /**
     * Adds a membership of the member role of the user to the tenant, committed as addOwner() commits one, and the
     * tuple of OpenFGA that makes the user its member.
     */
    public static function addMember(ContainerInterface $container, Ulid $tenantId, Uuid $member): void
    {
        self::addMembership($container, $tenantId, $member, Membership::member(...));
        AuthorizationTuples::member($container, $tenantId, $member);
    }

    /**
     * Adds a role of the tenant's own, committed as addOwner() commits a membership, without a tuple of OpenFGA.
     *
     * @param list<RolePermission> $permissions
     */
    public static function addRole(ContainerInterface $container, Ulid $tenantId, string $name, array $permissions): Ulid
    {
        return self::persistIn($container, $tenantId, static fn(Tenant $tenant, DateTimeImmutable $now): Role => Role::custom($tenant, Role::newId(), $name, $permissions, $now))->id();
    }

    /**
     * Adds a default role, which a tenant that no command created lacks, without a tuple of OpenFGA.
     */
    public static function addDefaultRole(ContainerInterface $container, Ulid $tenantId, DefaultRole $role): Ulid
    {
        return self::persistIn($container, $tenantId, static fn(Tenant $tenant, DateTimeImmutable $now): Role => Role::default($tenant, Role::newId(), $role, $now))->id();
    }

    /**
     * Adds a group with the members of the tenant $members, committed as addOwner() commits a membership, without a tuple
     * of OpenFGA.
     */
    public static function addGroup(ContainerInterface $container, Ulid $tenantId, string $name, Uuid ...$members): Ulid
    {
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return self::persistIn($container, $tenantId, static function (Tenant $tenant, DateTimeImmutable $now) use ($entityManager, $members, $name): Group {
            $group = Group::create($tenant, Group::newId(), $name, '', $now);
            foreach ($members as $userId) {
                $membership = $entityManager->getRepository(Membership::class)->findOneBy(['tenant' => $tenant, 'userId' => $userId]);
                Assert::assertInstanceOf(Membership::class, $membership);
                $entityManager->persist($group->admit(GroupMember::newId(), $membership, GroupMemberOrigin::Manual, $now));
            }

            return $group;
        })->id();
    }

    /**
     * Assigns the role of the tenant to a member of it, by the principal id, or to a group of it, committed as addOwner()
     * commits a membership, without a tuple of OpenFGA.
     */
    public static function assignRole(ContainerInterface $container, Ulid $tenantId, Ulid $roleId, Uuid|Ulid $assignee): Ulid
    {
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return self::persistIn($container, $tenantId, static function (Tenant $tenant, DateTimeImmutable $now) use ($entityManager, $roleId, $assignee): RoleAssignment {
            $role = $entityManager->getRepository(Role::class)->findOneBy(['tenant' => $tenant, 'id' => $roleId]);
            $to = $assignee instanceof Ulid
                ? $entityManager->getRepository(Group::class)->findOneBy(['tenant' => $tenant, 'id' => $assignee])
                : $entityManager->getRepository(Membership::class)->findOneBy(['tenant' => $tenant, 'userId' => $assignee]);
            Assert::assertInstanceOf(Role::class, $role);
            Assert::assertNotNull($to);

            return RoleAssignment::of($tenant, RoleAssignment::newId(), $role, $to, $now);
        })->id();
    }

    /**
     * Adds an open invitation, committed as addOwner() commits a membership, without an email.
     */
    public static function addInvitation(ContainerInterface $container, Ulid $tenantId, Uuid $inviterId, string $email, InvitationToken $token): Ulid
    {
        return self::persistIn($container, $tenantId, static fn(Tenant $tenant, DateTimeImmutable $now): Invitation => Invitation::create($tenant, Invitation::newId(), $inviterId, $email, $token, $now))->id();
    }

    /**
     * Stores the user record of the principal, which a membership needs, with the name or without one, outside every tenant
     * with the audit event of a command of the service test.
     */
    public static function storeUser(ContainerInterface $container, Uuid $principalId, ?string $name = null): void
    {
        $users = $container->get(UserRepository::class);
        $transaction = $container->get(TenantTransaction::class);
        $context = $container->get(TenantContext::class);
        Assert::assertInstanceOf(UserRepository::class, $users);
        Assert::assertInstanceOf(TenantContext::class, $context);
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);

        $context->reset();
        $transaction->run(static fn() => CommandFlush::run($container, static function () use ($users, $principalId, $name): void {
            $users->provision($principalId, $name, null);
        }));
    }

    private static function organizationOf(ContainerInterface $container, Ulid $organizationId): Organization
    {
        $transaction = $container->get(TenantTransaction::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $organization = $transaction->run(static fn(): ?Organization => $entityManager->find(Organization::class, $organizationId));
        Assert::assertInstanceOf(Organization::class, $organization);

        return $organization;
    }

    /**
     * @param callable(Tenant, Ulid, Uuid, DateTimeImmutable): Membership $membership
     */
    private static function addMembership(ContainerInterface $container, Ulid $tenantId, Uuid $user, callable $membership): void
    {
        self::storeUser($container, $user);
        self::persistIn($container, $tenantId, static fn(Tenant $tenant, DateTimeImmutable $now): Membership => $membership($tenant, Membership::newId(), $user, $now));
    }

    /**
     * Stores the row in the tenant's own transaction with the audit events of a command of the service test.
     *
     * @template T of object
     *
     * @param callable(Tenant, DateTimeImmutable): T $row
     *
     * @return T
     */
    private static function persistIn(ContainerInterface $container, Ulid $tenantId, callable $row): object
    {
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertInstanceOf(TenantContext::class, $context);
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $context->reset();
        $context->enter($tenantId);
        try {
            return $transaction->run(static function () use ($container, $entityManager, $tenantId, $row): object {
                $tenant = $entityManager->find(Tenant::class, $tenantId);
                Assert::assertInstanceOf(Tenant::class, $tenant);
                $stored = $row($tenant, new DateTimeImmutable());
                CommandFlush::run($container, static fn() => $entityManager->persist($stored));

                return $stored;
            });
        } finally {
            $entityManager->clear();
            $context->reset();
        }
    }
}

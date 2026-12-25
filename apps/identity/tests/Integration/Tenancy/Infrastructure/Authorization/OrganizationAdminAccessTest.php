<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\RevokeOrganizationAdminCommand;
use GardenManager\Identity\Tenancy\Application\Command\SignUpCommand;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\AccessTupleWriter;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\ActingPrincipal;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The order of the grants and revocations of an organization admin, by commands on command.bus outside every tenant,
 * against the OpenFGA of the test run and the test database.
 */
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(AccessTupleWriter::class)]
final class OrganizationAdminAccessTest extends KernelTestCase
{
    use RecordsSpans;

    private Uuid $admin;
    private Uuid $user;
    private Ulid $organization;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->admin = self::principalId();
        $this->user = self::principalId();
        $this->organization = StoredTenants::organization(self::getContainer(), $this->admin);
        StoredTenants::storeUser(self::getContainer(), $this->user);
    }

    #[TestWith([false], 'a new admin')]
    #[TestWith([true], 'a repeated grant')]
    public function testAnAdminWhoWasRevokedBeforeTheTupleWasWrittenHoldsNothing(bool $repeated): void
    {
        if ($repeated) {
            self::dispatch(self::getContainer(), $this->grant());
        }

        self::dispatch(self::getContainer(), $this->grant(), overtakenBy: $this->revokeInAnotherProcess(...));

        self::assertSame([$this->admin->toRfc4122()], TenancyRows::adminsOf($this->organization->toRfc4122()));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->user->toRfc4122(), 'admin', 'organization:' . $this->organization));
        self::assertSame([$this->tuple($this->admin)], TupleReads::of(self::getContainer(), 'organization:' . $this->organization));
        self::assertSame([[], []], [CapturedLog::messages('warning'), CapturedLog::messages('error')]);
    }

    #[TestWith([false], 'a new admin')]
    #[TestWith([true], 'a repeated grant')]
    public function testARevocationWaitsUntilTheTupleOfTheGrantIsWritten(bool $repeated): void
    {
        if ($repeated) {
            self::dispatch(self::getContainer(), $this->grant());
        }

        $locks = $this->locksWhileWriting($this->grant(), 'organization_admin', ['organization_id' => $this->organization->toRfc4122(), 'user_id' => $this->user->toRfc4122()]);

        self::assertSame(['55P03'], $locks);
        self::assertContains($this->tuple($this->user), TupleReads::of(self::getContainer(), 'organization:' . $this->organization));
    }

    public function testAGrantWaitsUntilTheRevocationBeforeItEnds(): void
    {
        self::dispatch(self::getContainer(), $this->grant());

        self::assertSame(['55P03'], $this->locksWhileWriting($this->revocation(), 'organization', ['id' => $this->organization->toRfc4122()]));
        self::dispatch(self::getContainer(), $this->grant());

        self::assertContains($this->tuple($this->user), TupleReads::of(self::getContainer(), 'organization:' . $this->organization));
    }

    public function testTheTenantOfASignUpWhoseAdminWasRevokedMeanwhileIsProvisioned(): void
    {
        [$organization, $tenant] = [Organization::newId(), Tenant::newId()];
        ActingPrincipal::is(self::getContainer(), $this->user);

        self::dispatch(self::getContainer(), new SignUpCommand(Principal::user($this->user), $organization, $tenant, 'Jo', true), overtakenBy: static function () use ($organization): void {
            self::assertSame(1, self::system()->delete('organization_admin', ['organization_id' => $organization->toRfc4122()]));
        });

        self::assertSame([], TupleReads::of(self::getContainer(), 'organization:' . $organization));
        Provisioning::complete(self::getContainer(), $tenant);
        $granted = TupleReads::of(self::getContainer(), 'tenant:' . $tenant);
        self::assertContains(sprintf('tenant:%s#organization@organization:%s', $tenant, $organization), $granted);
        self::assertContains(sprintf('tenant:%s#owner@user:%s', $tenant, $this->user->toRfc4122()), $granted);
        self::assertNotSame([], array_filter($granted, static fn(string $tuple): bool => str_contains($tuple, '@role:')));
    }

    /**
     * Revokes the admin by its command in a kernel of its own, with its own connection and entity manager.
     */
    private function revokeInAnotherProcess(): void
    {
        $kernel = self::createKernel();
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            self::dispatch($container, $this->revocation());
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * Dispatches the command, and at each write to OpenFGA tries to lock the row for update on another connection.
     *
     * @param array<string, string> $row
     *
     * @return list<string|null> the SQLSTATE of each try, null for one that got the lock
     */
    private function locksWhileWriting(Command $command, string $table, array $row): array
    {
        $client = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        $system = self::system();
        $system->executeStatement("SET lock_timeout = '200ms'");
        $tries = [];
        $client->before = static function (string $url) use ($system, $table, $row, &$tries): void {
            if (!str_ends_with($url, '/write')) {
                return;
            }
            $locked = $system->createQueryBuilder()->select('1')->from($table)->forUpdate();
            foreach ($row as $column => $value) {
                $locked->andWhere(sprintf('%s = %s', $column, $locked->createNamedParameter($value)));
            }
            try {
                self::assertNotSame([], $locked->fetchFirstColumn(), 'The row to lock is there.');
                $tries[] = null;
            } catch (DriverException $refused) {
                $tries[] = $refused->getSQLState();
            }
        };
        try {
            self::dispatch(self::getContainer(), $command);
        } finally {
            $client->before = null;
            $system->close();
        }

        return $tries;
    }

    /**
     * Dispatches the command outside every tenant and runs $overtakenBy between its commit and the write of its tuples.
     *
     * @param (callable(): void)|null $overtakenBy
     */
    private static function dispatch(ContainerInterface $container, Command $command, ?callable $overtakenBy = null): void
    {
        $transaction = $container->get(TenantTransaction::class);
        $commands = $container->get(CommandBus::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        $transaction->run(static function () use ($transaction, $commands, $command, $overtakenBy): void {
            if (null !== $overtakenBy) {
                $transaction->afterCommit($overtakenBy);
            }
            $commands->dispatch($command);
        });
    }

    private function grant(): GrantOrganizationAdminCommand
    {
        return new GrantOrganizationAdminCommand(Principal::user($this->admin), $this->organization, $this->user);
    }

    private function revocation(): RevokeOrganizationAdminCommand
    {
        return new RevokeOrganizationAdminCommand(Principal::user($this->admin), $this->organization, $this->user);
    }

    private function tuple(Uuid $user): string
    {
        return sprintf('organization:%s#admin@user:%s', $this->organization, $user->toRfc4122());
    }

    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }

    private static function system(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(str_replace('//identity_app:', '//identity_system:', $url)));
    }
}

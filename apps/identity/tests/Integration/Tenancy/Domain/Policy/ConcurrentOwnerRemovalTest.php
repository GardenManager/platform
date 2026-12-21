<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Domain\Policy;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Domain\Policy\LastOwnerPolicy;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The two owners of a tenant leave it at the same time, each in a request of its own: a lock of the membership table,
 * which conflicts with the lock for update of the policy, holds both requests at that lock until this test releases
 * them.
 */
#[CoversClass(LastOwnerPolicy::class)]
final class ConcurrentOwnerRemovalTest extends KernelTestCase
{
    use ConcurrentCallers;
    use SelfSignUp;

    public function testTwoOwnersWhoLeaveAtTheSameTimeLeaveExactlyOneOwner(): void
    {
        $subjects = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        $owners = array_map(static fn(string $subject): string => self::principalIdOf($subject)->toRfc4122(), $subjects);
        $tenant = StoredTenants::create(self::getContainer(), owner: Uuid::fromString($owners[0]));
        StoredTenants::addOwner(self::getContainer(), $tenant, Uuid::fromString($owners[1]));
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE membership IN EXCLUSIVE MODE'),
            sprintf('/v1/tenants/%s/tenancy-probe/leave', $tenant),
            $subjects,
            ['{}'],
        );

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([204, 409], $statuses, implode("\n", array_column($answers, 'output')));
        $stayed = [];
        foreach ($answers as $index => $answer) {
            if (409 === $answer['status']) {
                self::assertSame('tenant-last-owner', $answer['body']['type'] ?? null);
                $stayed[] = $owners[$index] ?? '';
            }
        }
        $left = array_values(array_diff($owners, $stayed));
        self::assertSame(array_map(static fn(string $owner): array => ['user_id' => $owner, 'role' => 'owner'], $stayed), TenancyRows::membershipsOf($tenant->toRfc4122()));
        foreach ($stayed as $owner) {
            self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $owner, 'owner', 'tenant:' . $tenant));
        }
        foreach ($left as $owner) {
            self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $owner, 'owner', 'tenant:' . $tenant));
        }
    }
}

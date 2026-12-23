<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use GardenManager\Platform\Api\Idempotency\PurgeExpiredKeysCommand;
use GardenManager\Platform\Persistence\System\SystemConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The purge of identity as its container runs it: on the system role, which sees the keys of every tenant and of none.
 */
#[CoversClass(PurgeExpiredKeysCommand::class)]
final class IdempotencyKeyPurgeTest extends KernelTestCase
{
    public function testTheExpiredKeysOfEveryTenantAndOfNoneAreDeletedAndTheFreshOnesStay(): void
    {
        $system = self::getContainer()->get(SystemConnection::class);
        self::assertInstanceOf(SystemConnection::class, $system);
        $principal = 'user:' . Uuid::v4()->toRfc4122();
        foreach ([new Ulid()->toRfc4122(), new Ulid()->toRfc4122(), null] as $tenant) {
            foreach (['expired' => '-25 hours', 'fresh' => '-23 hours'] as $key => $age) {
                $system->insert(IdempotencyStore::TABLE, [
                    'id' => new Ulid()->toRfc4122(),
                    'tenant_id' => $tenant,
                    'principal' => $principal,
                    'idempotency_key' => $key,
                    'fingerprint' => str_repeat('0', 64),
                    'created_at' => new DateTimeImmutable($age),
                ], ['created_at' => Types::DATETIMETZ_IMMUTABLE]);
            }
        }

        $purge = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find(PurgeExpiredKeysCommand::NAME));

        self::assertSame(0, $purge->execute([]));
        self::assertSame(['fresh', 'fresh', 'fresh'], $system->fetchFirstColumn('SELECT idempotency_key FROM idempotency_key WHERE principal = ?', [$principal]));
    }
}

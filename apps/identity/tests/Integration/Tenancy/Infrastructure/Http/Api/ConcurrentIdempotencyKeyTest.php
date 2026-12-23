<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Ten requests of one principal with the same Idempotency-Key at the same time: a claim of the key, which this test
 * inserts and rolls back, stops each of them at the claim of its own.
 */
#[CoversClass(IdempotencyStore::class)]
final class ConcurrentIdempotencyKeyTest extends KernelTestCase
{
    use ConcurrentCallers;
    use SelfSignUp;

    public function testTenConcurrentRequestsWithOneKeyCreateOneOrganizationAndGetItsAnswer(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $name = sprintf('Concurrent %s', $subject);
        $key = Uuid::v4()->toRfc4122();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        StoredTenants::storeUser(self::getContainer(), self::principalIdOf($subject));

        $answers = self::race($connection, $transaction, static fn(Connection $connection): int|string => $connection->insert(IdempotencyStore::TABLE, [
            'id' => new Ulid()->toRfc4122(),
            'principal' => 'user:' . self::principalIdOf($subject)->toRfc4122(),
            'idempotency_key' => $key,
            'fingerprint' => str_repeat('0', 64),
            'created_at' => '2026-12-13 09:00:00+00',
        ]), '/v1/organizations', $subject, [
            json_encode(['email' => 'lee@example.com', 'email_verified' => true], JSON_THROW_ON_ERROR),
            json_encode(['name' => $name], JSON_THROW_ON_ERROR),
            $key,
        ]);

        self::assertSame(1, TenancyRows::organizationsNamed($name));
        self::assertSame([201], array_values(array_unique(array_column($answers, 'status'))), implode("\n", array_column($answers, 'output')));
        self::assertCount(1, array_unique(array_map(static fn(array $answer): string => json_encode($answer['body'], JSON_THROW_ON_ERROR), $answers)));
        $replayCounts = array_count_values(array_map(static fn(array $answer): string => $answer['replayed'] ?? '', $answers));
        ksort($replayCounts);
        self::assertSame(['' => 1, 'true' => 9], $replayCounts);
    }
}

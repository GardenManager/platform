<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Ten login hooks of one user with the same new name at the same time: a table lock of this test lets each of them read
 * the old name and stops it before it locks the record.
 */
#[CoversClass(DoctrineUserRepository::class)]
final class ConcurrentProfileChangeTest extends KernelTestCase
{
    use ConcurrentCallers;
    use SelfSignUp;

    public function testTenConcurrentLoginHooksWithTheSameNewNameAreOneChange(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $principalId = self::principalIdOf($subject);
        StoredTenants::storeUser(self::getContainer(), $principalId, 'Kim Example');
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE app_user IN EXCLUSIVE MODE'),
            '/v1/me/session',
            $subject,
            [json_encode(['name' => 'Kim Renamed'], JSON_THROW_ON_ERROR)],
        );

        foreach ($answers as $answer) {
            self::assertSame(200, $answer['status'], $answer['output']);
            self::assertSame('Kim Renamed', $answer['body']['displayName'] ?? null, $answer['output']);
        }
        self::assertSame(['update identity.user'], TenancyRows::cellChangesOf($principalId));
    }
}

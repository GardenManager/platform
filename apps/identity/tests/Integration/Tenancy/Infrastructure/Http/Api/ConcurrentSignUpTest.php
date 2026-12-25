<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineOrganizationRepository;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Ten first sign-ups of one principal at the same time: a personal organization of the principal, which this test
 * inserts and rolls back, stops each of them at the insert of its own.
 */
#[CoversClass(DoctrineOrganizationRepository::class)]
final class ConcurrentSignUpTest extends KernelTestCase
{
    use ConcurrentCallers;
    use SelfSignUp;

    public function testTenConcurrentFirstSignUpsLeaveOneOrganizationWithOneTenantAndOneStartOfItsProvisioning(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $principalId = self::principalIdOf($subject);
        StoredTenants::storeUser(self::getContainer(), $principalId);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race($connection, $transaction, static fn(Connection $connection): int|string => $connection->insert('organization', [
            'id' => new Ulid()->toRfc4122(),
            'name' => 'Held by the test',
            'created_at' => '2026-12-13 09:00:00+00',
            'personal_principal_id' => $principalId->toRfc4122(),
        ]), '/v1/me/sign-up', $subject, [json_encode(['name' => 'Kim Example', 'email' => 'kim@example.com', 'email_verified' => true], JSON_THROW_ON_ERROR)]);

        $organizations = TenancyRows::personalOrganizationsOf($principalId);
        self::assertCount(1, $organizations);
        self::assertSame(['create identity.organization'], TenancyRows::cellChangesOf($principalId), 'Only the sign-up that stored it records it.');
        $tenants = TenancyRows::tenantsOf($organizations[0]['id']);
        self::assertCount(1, $tenants);
        self::assertSame('provisioning', $tenants[0]['status']);
        self::assertSame(1, TenancyRows::startsOf($tenants[0]['tenant_id']));
        foreach ($answers as $answer) {
            self::assertSame(200, $answer['status'], $answer['output']);
            self::assertSame(Ulid::fromString($organizations[0]['id'])->toBase32(), $answer['body']['id'] ?? null, $answer['output']);
        }
    }
}

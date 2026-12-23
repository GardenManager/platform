<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * PATCHes that name the same version at the same time: a lock on the tenants, which this test takes and releases, stops
 * each of them where it locks its tenant, before it compares its version.
 */
#[CoversClass(VersionStale::class)]
final class ConcurrentChangeTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;
    use SelfSignUp;

    #[TestWith([''], 'the tenant')]
    #[TestWith(['/groups'], 'a group')]
    #[TestWith(['/roles'], 'a role')]
    public function testOneOfFiveChangesOfTheSameVersionPassesAndTheOthersAreStale(string $collection): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject);
        $tenant = StoredTenants::create(self::getContainer(), owner: self::principalIdOf($subject));
        self::startSession($client, $token);
        $uri = sprintf('/v1/tenants/%s%s', $tenant, $collection);
        if ('' !== $collection) {
            $created = self::call($client, 'POST', $uri, $token, ['name' => 'Pruners']);
            self::assertIsString($created['id'] ?? null);
            $uri .= '/' . $created['id'];
        }
        self::call($client, 'GET', $uri, $token);
        $etag = $client->getResponse()->headers->get('ETag');
        self::assertIsString($etag);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $context->enter($tenant);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            $uri,
            array_fill(0, 5, $subject),
            ['{}', '{"name":"Changed"}', $etag],
            method: 'PATCH',
        );

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([200, 412, 412, 412, 412], $statuses, implode("\n", array_column($answers, 'output')));
        self::assertCount(4, array_filter($answers, static fn(array $answer): bool => 'version-stale' === ($answer['body']['type'] ?? null)));
    }
}

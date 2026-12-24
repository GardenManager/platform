<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\User\Infrastructure\Http\Api\MeProvider;
use GardenManager\Identity\User\Infrastructure\Http\Api\StartSessionProcessor;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * GET /v1/me and the login hook on a database session whose transactions are read-only, where PostgreSQL refuses any write.
 */
#[CoversClass(MeProvider::class)]
#[CoversClass(StartSessionProcessor::class)]
#[CoversClass(DoctrineUserRepository::class)]
final class MeReadOnlyTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private KernelBrowser $client;
    private Connection $connection;
    private string $subject;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $connection = $entityManager->getConnection();
        $this->connection = $connection;
        $this->subject = Uuid::v4()->toRfc4122();
        $this->token = StubOidcProvider::accessToken($this->subject, ['name' => 'Grace Example']);
        self::call($this->client, 'POST', '/v1/me/session', $this->token);
        self::assertResponseStatusCodeSame(200);
        $this->native()->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
    }

    protected function tearDown(): void
    {
        $this->native()->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE');
        parent::tearDown();
    }

    /**
     * The session below the tenant connection, which refuses a statement outside a transaction.
     */
    private function native(): PDO
    {
        $native = $this->connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }

    public function testMeReadsTheRecordWithoutWriting(): void
    {
        $me = self::call($this->client, 'GET', '/v1/me', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Grace Example', $me['displayName'] ?? null);
    }

    public function testALoginHookWithTheSameProfileWritesNothing(): void
    {
        $me = self::call($this->client, 'POST', '/v1/me/session', $this->token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Grace Example', $me['displayName'] ?? null);
    }

    public function testTheSessionRefusesTheWriteOfALoginHookWithAChangedName(): void
    {
        $renamed = StubOidcProvider::accessToken($this->subject, ['name' => 'Grace Renamed']);

        $problem = self::call($this->client, 'POST', '/v1/me/session', $renamed);

        self::assertResponseStatusCodeSame(500);
        self::assertIsString($problem['detail'] ?? null);
        self::assertStringContainsString('read-only transaction', $problem['detail']);
    }
}

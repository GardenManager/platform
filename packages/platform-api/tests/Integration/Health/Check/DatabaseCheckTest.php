<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Integration\Health\Check;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Api\Health\Check\DatabaseCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseCheck::class)]
final class DatabaseCheckTest extends TestCase
{
    public function testPassesAgainstTheTestDatabase(): void
    {
        $connection = $this->connect((string) getenv('PLATFORM_TEST_DATABASE_URL'));

        new DatabaseCheck($connection)->check();

        self::assertTrue($connection->isConnected());
        self::assertFalse($connection->isTransactionActive());
    }

    public function testFailsWhenTheDatabaseRefusesTheConnection(): void
    {
        $url = (string) preg_replace('#//platform_app:[^@]*@#', '//platform_app:wrong@', (string) getenv('PLATFORM_TEST_DATABASE_URL'));

        $this->expectException(DbalException::class);
        new DatabaseCheck($this->connect($url))->check();
    }

    private function connect(string $url): Connection
    {
        self::assertNotSame('', $url, 'PLATFORM_TEST_DATABASE_URL is not set; run the tests through make test.');

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}

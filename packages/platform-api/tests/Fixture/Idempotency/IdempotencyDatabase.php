<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;

/**
 * platform_test: its owner creates the table of the idempotency keys and the plants the probe creates, and the app
 * role, which the kernel uses, reads and writes them.
 */
final class IdempotencyDatabase
{
    public const string PLANTS = 'idempotency_plant';

    public static function app(): Connection
    {
        return self::connect('PLATFORM_TEST_DATABASE_URL');
    }

    /**
     * Creates the table of the idempotency keys anew and empties the plants.
     */
    public static function reset(): Connection
    {
        $owner = self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
        $owner->executeStatement('DROP TABLE IF EXISTS idempotency_key');
        $owner->executeStatement(<<<'SQL'
            CREATE TABLE idempotency_key (
                id UUID PRIMARY KEY,
                principal VARCHAR(255) NOT NULL,
                idempotency_key VARCHAR(255) NOT NULL,
                fingerprint VARCHAR(64) NOT NULL,
                response_status INT DEFAULT NULL,
                response_headers JSON DEFAULT NULL,
                response_body TEXT DEFAULT NULL,
                resource_id UUID DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                UNIQUE (principal, idempotency_key)
            )
            SQL);
        $owner->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %s (id TEXT PRIMARY KEY, name TEXT NOT NULL)', self::PLANTS));
        $owner->executeStatement(sprintf('TRUNCATE %s', self::PLANTS));

        return $owner;
    }

    private static function connect(string $variable): Connection
    {
        $url = getenv($variable);
        if (!is_string($url) || '' === $url) {
            throw new LogicException(sprintf('%s is not set; run the tests through make test.', $variable));
        }

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }
}

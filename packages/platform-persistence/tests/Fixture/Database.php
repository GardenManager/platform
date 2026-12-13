<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Persistence\Tests\Fixture\Entity\Probe;
use LogicException;
use PDO;

/**
 * platform_test as its owner, who creates the probe tables, and the native connection below a DBAL connection, which
 * no middleware guards.
 */
final class Database
{
    /**
     * A table whose unique constraint fails at COMMIT.
     */
    public const string DEFERRED_TABLE = 'persistence_deferred';

    public static function owner(): Connection
    {
        $url = getenv('PLATFORM_TEST_OWNER_DATABASE_URL');
        if (!is_string($url) || '' === $url) {
            throw new LogicException('PLATFORM_TEST_OWNER_DATABASE_URL is not set; run the tests through make test.');
        }
        $owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $owner->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %s (id text PRIMARY KEY, note text NOT NULL)', Probe::TABLE));
        $owner->executeStatement(sprintf(
            'CREATE TABLE IF NOT EXISTS %s (id text NOT NULL, CONSTRAINT %1$s_id UNIQUE (id) DEFERRABLE INITIALLY DEFERRED)',
            self::DEFERRED_TABLE,
        ));
        $owner->executeStatement(sprintf('TRUNCATE %s, %s', Probe::TABLE, self::DEFERRED_TABLE));

        return $owner;
    }

    public static function native(Connection $connection): PDO
    {
        $native = $connection->getNativeConnection();
        if (!$native instanceof PDO) {
            throw new LogicException(sprintf('The native connection is a %s, not a PDO.', get_debug_type($native)));
        }

        return $native;
    }

    /**
     * The value of $sql on the native connection, as no request or transaction of the middleware sees it.
     */
    public static function nativeValue(Connection $connection, string $sql): mixed
    {
        $statement = self::native($connection)->query($sql);
        if (false === $statement) {
            throw new LogicException(sprintf('The native connection did not run "%s".', $sql));
        }

        return $statement->fetchColumn();
    }
}

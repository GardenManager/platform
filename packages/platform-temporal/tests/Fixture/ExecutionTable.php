<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Temporal\Activity\ExecutionRecords;
use LogicException;

/**
 * The activity_execution table in platform_test, created by platform_owner.
 */
final class ExecutionTable
{
    /**
     * Creates the table again, empty.
     */
    public static function create(): void
    {
        $table = Table::editor()
            ->setUnquotedName(ExecutionRecords::TABLE)
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('workflow_id')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('run_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('activity_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('activity_type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('result')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('recorded_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('activity_execution_key')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'run_id', 'activity_id')->create())
            ->create();
        $owner = self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
        try {
            foreach (['DROP TABLE IF EXISTS ' . ExecutionRecords::TABLE, ...$owner->getDatabasePlatform()->getCreateTableSQL($table)] as $statement) {
                $owner->executeStatement($statement);
            }
        } finally {
            $owner->close();
        }
    }

    public static function drop(): void
    {
        $owner = self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
        $owner->executeStatement('DROP TABLE IF EXISTS ' . ExecutionRecords::TABLE);
        $owner->close();
    }

    /**
     * A session of its own, as another activity process of the worker has.
     */
    public static function session(): Connection
    {
        return self::connect('PLATFORM_TEST_DATABASE_URL');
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

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\System\SystemConnectionFactory;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The workflow_start table in platform_test, created by platform_owner, with forced row-level security that only
 * platform_system passes.
 */
final class StartTable
{
    public const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    /**
     * Creates the table again, empty.
     */
    public static function create(): void
    {
        $table = Table::editor()
            ->setUnquotedName('workflow_start')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('workflow_type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('workflow_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('task_queue')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('input')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('traceparent')->setTypeName(Types::STRING)->setLength(55)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('next_attempt_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('refusals')->setTypeName(Types::INTEGER)->setDefaultValue(0)->create(),
                Column::editor()->setUnquotedName('last_refusal')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->create();
        $owner = self::owner();
        try {
            foreach ([
                'DROP TABLE IF EXISTS workflow_start',
                ...$owner->getDatabasePlatform()->getCreateTableSQL($table),
                'ALTER TABLE workflow_start ENABLE ROW LEVEL SECURITY',
                'ALTER TABLE workflow_start FORCE ROW LEVEL SECURITY',
            ] as $statement) {
                $owner->executeStatement($statement);
            }
        } finally {
            $owner->close();
        }
    }

    public static function drop(): void
    {
        $owner = self::owner();
        $owner->executeStatement('DROP TABLE IF EXISTS workflow_start');
        $owner->close();
    }

    public static function system(): SystemConnection
    {
        return SystemConnectionFactory::create(self::url('PLATFORM_TEST_SYSTEM_DATABASE_URL'));
    }

    /**
     * Writes a start of a tenant of its own.
     *
     * @param list<string> $input
     */
    public static function write(SystemConnection $system, string $workflowId, DateTimeImmutable $at, array $input = []): void
    {
        $system->insert('workflow_start', [
            'tenant_id' => new Ulid()->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'workflow_type' => 'provisioning',
            'workflow_id' => $workflowId,
            'task_queue' => 'identity',
            'input' => $input,
            'traceparent' => self::TRACEPARENT,
            'created_at' => $at,
            'next_attempt_at' => $at,
        ], ['input' => Types::JSON, 'created_at' => Types::DATETIMETZ_IMMUTABLE, 'next_attempt_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    private static function owner(): Connection
    {
        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(self::url('PLATFORM_TEST_OWNER_DATABASE_URL')));
    }

    private static function url(string $variable): string
    {
        $url = getenv($variable);

        return is_string($url) && '' !== $url ? $url : throw new LogicException(sprintf('%s is not set; run the tests through make test.', $variable));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\MatchType;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use LogicException;
use stdClass;

/**
 * The tables of the audit fixtures in platform_test, created again by platform_owner: the outbox of the service
 * template, the gardens and the nurseries, which belong to no tenant, the beds, a tenant table, and their neighbouring gardens, the
 * seedlings in beds and trays, a tenant table, and the trays and their allotments, which have no row-level security, so
 * that a test reaches the tray of another tenant. The optional tray of a seedling and bed of a tray are optional
 * references: a foreign key MATCH FULL and a CHECK that ties its tenant column to tenant_id.
 * platform_system reads them past row-level security.
 */
final class Tables
{
    public static function create(): void
    {
        $owner = self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
        try {
            $platform = $owner->getDatabasePlatform();
            foreach ([
                'DROP TABLE IF EXISTS audit_seedling',
                'DROP TABLE IF EXISTS audit_tray',
                'DROP TABLE IF EXISTS audit_allotment',
                'DROP TABLE IF EXISTS audit_bed_neighbour',
                'DROP TABLE IF EXISTS audit_bed',
                'DROP TABLE IF EXISTS audit_garden',
                'DROP TABLE IF EXISTS audit_nursery',
                'DROP TABLE IF EXISTS outbox',
                ...$platform->getCreateTableSQL(self::outbox()),
                'ALTER TABLE outbox ALTER COLUMN position SET GENERATED ALWAYS',
                'ALTER TABLE outbox ADD CONSTRAINT outbox_aggregate_version UNIQUE NULLS NOT DISTINCT (tenant_id, aggregateid, aggregate_version)',
                ...self::policy('outbox', 'IS NOT DISTINCT FROM'),
                'REVOKE UPDATE, DELETE ON outbox FROM platform_app',
                ...$platform->getCreateTableSQL(self::gardens()),
                ...$platform->getCreateTableSQL(self::nurseries()),
                ...$platform->getCreateTableSQL(self::beds()),
                ...self::policy('audit_bed', '='),
                ...$platform->getCreateTableSQL(self::neighbours()),
                ...self::policy('audit_bed_neighbour', '='),
                ...$platform->getCreateTableSQL(self::allotments()),
                ...$platform->getCreateTableSQL(self::trays()),
                'ALTER TABLE audit_tray ADD CONSTRAINT audit_tray_bed_tenant CHECK (bed_tenant_id = tenant_id)',
                ...$platform->getCreateTableSQL(self::seedlings()),
                'ALTER TABLE audit_seedling ADD CONSTRAINT audit_seedling_tray_tenant CHECK (tray_tenant_id = tenant_id)',
                ...self::policy('audit_seedling', '='),
            ] as $statement) {
                $owner->executeStatement($statement);
            }
        } finally {
            $owner->close();
        }
    }

    /**
     * The events of the outbox of the type, oldest first, with the tenant of their row.
     *
     * @phpstan-impure
     *
     * @return list<array{tenant_id: string|null, event: stdClass}>
     */
    public static function outboxEvents(string $type): array
    {
        $system = self::system();
        try {
            $rows = $system->createQueryBuilder()
                ->select('tenant_id', 'payload')
                ->from('outbox')
                ->where('type = :type')
                ->setParameter('type', $type)
                ->orderBy('position')
                ->executeQuery()
                ->fetchAllAssociative();
        } finally {
            $system->close();
        }
        $events = [];
        foreach ($rows as $row) {
            $tenant = $row['tenant_id'] ?? null;
            $payload = $row['payload'] ?? null;
            $event = is_string($payload) ? json_decode($payload, flags: JSON_THROW_ON_ERROR) : null;
            if (!$event instanceof stdClass || (null !== $tenant && !is_string($tenant))) {
                throw new LogicException('An outbox row holds no event.');
            }
            $events[] = ['tenant_id' => $tenant, 'event' => $event];
        }

        return $events;
    }

    /**
     * Makes PostgreSQL refuse every outbox row of the application until create().
     */
    public static function refuseOutboxRows(): void
    {
        $owner = self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
        try {
            $owner->executeStatement('REVOKE INSERT ON outbox FROM platform_app');
        } finally {
            $owner->close();
        }
    }

    /**
     * platform_system, which bypasses row-level security.
     */
    public static function system(): Connection
    {
        return self::connect('PLATFORM_TEST_SYSTEM_DATABASE_URL');
    }

    private static function outbox(): Table
    {
        return Table::editor()
            ->setUnquotedName('outbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('aggregatetype')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('aggregateid')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('aggregate_version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('topic')->setTypeName(Types::STRING)->setLength(249)->create(),
                Column::editor()->setUnquotedName('payload')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('traceparent')->setTypeName(Types::STRING)->setLength(55)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('published_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('outbox_pending')->setUnquotedColumnNames('position')->setPredicate('published_at IS NULL')->create())
            ->create();
    }

    private static function gardens(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_garden')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
    }

    private static function nurseries(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_nursery')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('owner')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('beds')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
    }

    private static function beds(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_bed')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('garden_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('status')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('planted_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('gardener_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('notes')->setTypeName(Types::TEXT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('label')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('lock_code')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('contact_email')->setTypeName(Types::STRING)->setLength(320)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_bed_garden')
                    ->setUnquotedReferencingColumnNames('garden_id')
                    ->setUnquotedReferencedTableName('audit_garden')
                    ->setUnquotedReferencedColumnNames('id')
                    ->create(),
            )
            ->create();
    }

    private static function neighbours(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_bed_neighbour')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('bed_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('garden_id')->setTypeName(Types::GUID)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'bed_id', 'garden_id')->create())
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_bed_neighbour_bed')
                    ->setUnquotedReferencingColumnNames('tenant_id', 'bed_id')
                    ->setUnquotedReferencedTableName('audit_bed')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_bed_neighbour_garden')
                    ->setUnquotedReferencingColumnNames('garden_id')
                    ->setUnquotedReferencedTableName('audit_garden')
                    ->setUnquotedReferencedColumnNames('id')
                    ->create(),
            )
            ->create();
    }

    private static function allotments(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_allotment')
            ->setColumns(Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create())
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id')->create())
            ->create();
    }

    private static function trays(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_tray')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('bed_tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('bed_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_tray_bed')
                    ->setUnquotedReferencingColumnNames('bed_tenant_id', 'bed_id')
                    ->setUnquotedReferencedTableName('audit_bed')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->setMatchType(MatchType::FULL)
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_tray_allotment')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('audit_allotment')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
            )
            ->create();
    }

    private static function seedlings(): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_seedling')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('bed_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('tray_tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('tray_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_seedling_allotment')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('audit_allotment')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_seedling_bed')
                    ->setUnquotedReferencingColumnNames('tenant_id', 'bed_id')
                    ->setUnquotedReferencedTableName('audit_bed')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('audit_seedling_tray')
                    ->setUnquotedReferencingColumnNames('tray_tenant_id', 'tray_id')
                    ->setUnquotedReferencedTableName('audit_tray')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->setMatchType(MatchType::FULL)
                    ->create(),
            )
            ->create();
    }

    /**
     * @return list<string>
     */
    private static function policy(string $table, string $comparison): array
    {
        $tenant = "NULLIF(current_setting('app.tenant_id', true), '')::uuid";

        return [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table),
            sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table),
            sprintf('CREATE POLICY tenant_isolation ON %1$s USING (tenant_id %2$s %3$s) WITH CHECK (tenant_id %2$s %3$s)', $table, $comparison, $tenant),
        ];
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

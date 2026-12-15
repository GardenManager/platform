<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * The inbox of the service template in platform_test, and consumer_sample, the table the handlers of the fixture
 * consumer write in the tenant of each event, or in none: the event id, its aggregate and version, the trace id the
 * handler ran in, and the order in which it ran.
 */
final class InboxTables
{
    /**
     * Creates both tables again, empty.
     */
    public static function create(): void
    {
        $inbox = Table::editor()
            ->setUnquotedName('inbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('processed_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('inbox_processed')->setUnquotedColumnNames('processed_at')->create())
            ->create();
        $sample = Table::editor()
            ->setUnquotedName('consumer_sample')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('aggregate')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('trace_id')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('handled')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();

        $owner = OutboxTable::owner();
        try {
            $platform = $owner->getDatabasePlatform();
            $statements = ['DROP TABLE IF EXISTS inbox', 'DROP TABLE IF EXISTS consumer_sample', ...$platform->getCreateTableSQL($inbox), ...$platform->getCreateTableSQL($sample)];
            foreach (['inbox', 'consumer_sample'] as $table) {
                $statements[] = sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table);
                $statements[] = sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table);
                $statements[] = sprintf(<<<'SQL'
                    CREATE POLICY tenant_isolation ON %s
                        USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                        WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                    SQL, $table);
            }
            $statements[] = 'REVOKE UPDATE, DELETE ON inbox FROM platform_app';
            foreach ($statements as $statement) {
                $owner->executeStatement($statement);
            }
        } finally {
            $owner->close();
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261215130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store pending CloudEvents in the outbox, and let the commands outside any tenant write the events of the tenant they create';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('outbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('aggregatetype')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('aggregateid')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('aggregate_version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('topic')->setTypeName(Types::STRING)->setLength(249)->create(),
                Column::editor()->setUnquotedName('payload')->setTypeName(Types::JSONB)->create(),
                Column::editor()->setUnquotedName('traceparent')->setTypeName(Types::STRING)->setLength(55)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('published_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('outbox_pending')->setUnquotedColumnNames('position')->setPredicate('published_at IS NULL')->create(),
                Index::editor()->setUnquotedName('outbox_published')->setUnquotedColumnNames('position')->setPredicate('published_at IS NOT NULL')->create(),
            )
            ->create();

        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }
        // Only the sequence assigns a position.
        $this->addSql('ALTER TABLE outbox ALTER COLUMN position SET GENERATED ALWAYS');
        $this->addSql('ALTER TABLE outbox ADD CONSTRAINT outbox_aggregate_version UNIQUE NULLS NOT DISTINCT (tenant_id, aggregateid, aggregate_version)');

        $this->addSql('ALTER TABLE outbox ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE outbox FORCE ROW LEVEL SECURITY');
        // An event of no tenant, a fact of the cell, shows only outside every tenant.
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON outbox
                USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // The commands that create a tenant run outside any tenant and write the events of that tenant.
        $this->addSql(<<<'SQL'
            CREATE POLICY outbox_creation ON outbox FOR INSERT
                WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NULL)
            SQL);
        // Only the relay, as the system role, marks or deletes an event.
        $this->addSql('REVOKE UPDATE, DELETE ON outbox FROM identity_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('outbox'));
    }
}

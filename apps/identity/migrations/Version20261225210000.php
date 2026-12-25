<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261225210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the activities of workflows that did their work, so that a repeated attempt does nothing';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('activity_execution')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('workflow_id')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('run_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('activity_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('activity_type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('result')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('recorded_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('activity_execution_key')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'run_id', 'activity_id')->create(),
                Index::editor()->setUnquotedName('activity_execution_recorded_at')->setUnquotedColumnNames('recorded_at')->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE activity_execution ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE activity_execution FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON activity_execution
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // Only the purge, as the system role, removes a record.
        $this->addSql('REVOKE UPDATE, DELETE ON activity_execution FROM identity_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('activity_execution'));
    }
}

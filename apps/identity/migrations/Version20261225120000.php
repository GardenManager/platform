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

final class Version20261225120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the workflows that commands ask for until the starter started them';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('workflow_start')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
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
            ->setIndexes(Index::editor()->setUnquotedName('workflow_start_position')->setUnquotedColumnNames('position')->create())
            ->create();

        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }
        // Only the sequence assigns a position.
        $this->addSql('ALTER TABLE workflow_start ALTER COLUMN position SET GENERATED ALWAYS');

        $this->addSql('ALTER TABLE workflow_start ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE workflow_start FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON workflow_start
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // The commands that create a tenant run outside any tenant and start the workflow of that tenant.
        $this->addSql(<<<'SQL'
            CREATE POLICY workflow_start_creation ON workflow_start FOR INSERT
                WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NULL)
            SQL);
        // Only the starter, as the system role, postpones or removes a start.
        $this->addSql('REVOKE UPDATE, DELETE ON workflow_start FROM identity_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('workflow_start'));
    }
}

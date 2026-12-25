<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261225230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the run of the workflow that suspends or resumes a tenant, and a version of its events besides that of its name';
    }

    public function up(Schema $schema): void
    {
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant
                ->dropColumnByUnquotedName('provisioning_run')
                ->addColumn(Column::editor()->setUnquotedName('workflow_run')->setTypeName(UlidType::NAME)->create())
                ->addColumn(Column::editor()->setUnquotedName('run_started_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create())
                ->addColumn(Column::editor()->setUnquotedName('run_ended_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create())
                ->addColumn(Column::editor()->setUnquotedName('revision')->setTypeName(Types::INTEGER)->setDefaultValue(1)->create());
        });
    }

    public function down(Schema $schema): void
    {
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant
                ->dropColumnByUnquotedName('revision')
                ->dropColumnByUnquotedName('run_ended_at')
                ->dropColumnByUnquotedName('run_started_at')
                ->dropColumnByUnquotedName('workflow_run')
                ->addColumn(Column::editor()->setUnquotedName('provisioning_run')->setTypeName(UlidType::NAME)->create());
        });
    }

    private function changeTenant(Schema $schema, callable $change): void
    {
        $tenant = $schema->getTable('tenant');
        $editor = $tenant->edit();
        $change($editor);
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($tenant, $editor->create())) as $sql) {
            $this->addSql($sql);
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the status that a tenant had before its deletion, until the deletion passes the point of no return';
    }

    public function up(Schema $schema): void
    {
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant->addColumn(Column::editor()->setUnquotedName('deleting_from')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create());
        });
    }

    public function down(Schema $schema): void
    {
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant->dropColumnByUnquotedName('deleting_from');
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

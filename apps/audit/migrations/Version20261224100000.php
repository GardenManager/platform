<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an entry of the audit log name no single resource, as the read of a list';
    }

    public function up(Schema $schema): void
    {
        $this->change(self::auditEntry(resourceRequired: true), self::auditEntry(resourceRequired: false));
    }

    public function down(Schema $schema): void
    {
        $this->change(self::auditEntry(resourceRequired: false), self::auditEntry(resourceRequired: true));
    }

    private function change(Table $from, Table $to): void
    {
        foreach ($this->platform->getAlterTableSQL($this->sm->createComparator()->compareTables($from, $to)) as $sql) {
            $this->addSql($sql);
        }
    }

    /**
     * The column that changes; the schema manager cannot read a partitioned table.
     */
    private static function auditEntry(bool $resourceRequired): Table
    {
        return Table::editor()
            ->setUnquotedName('audit_entry')
            ->setColumns(Column::editor()->setUnquotedName('resource_id')->setTypeName(Types::GUID)->setNotNull($resourceRequired)->create())
            ->create();
    }
}

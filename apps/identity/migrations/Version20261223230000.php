<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tell the members of a group that were added by hand from those that a group claim put into it';
    }

    public function up(Schema $schema): void
    {
        $this->change(static fn(Table $table): Table => $table->edit()
            ->addColumn(Column::editor()->setUnquotedName('origin')->setTypeName(Types::STRING)->setLength(16)->setDefaultValue('manual')->create())
            ->create());
        $this->addSql("ALTER TABLE group_member ADD CONSTRAINT group_member_origin_check CHECK (origin IN ('manual', 'claim'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE group_member DROP CONSTRAINT group_member_origin_check');
        $this->change(static fn(Table $table): Table => $table->edit()->dropColumnByUnquotedName('origin')->create());
    }

    /**
     * @param callable(Table): Table $change
     */
    private function change(callable $change): void
    {
        $schemas = $this->connection->createSchemaManager();
        $table = $schemas->introspectTableByUnquotedName('group_member');
        foreach ($this->platform->getAlterTableSQL($schemas->createComparator()->compareTables($table, $change($table))) as $sql) {
            $this->addSql($sql);
        }
    }
}

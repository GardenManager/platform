<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223235000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Version the memberships, whose role can change';
    }

    public function up(Schema $schema): void
    {
        $this->change(static fn(Table $table): Table => $table->edit()
            ->addColumn(Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->setDefaultValue(1)->create())
            ->create());
    }

    public function down(Schema $schema): void
    {
        $this->change(static fn(Table $table): Table => $table->edit()->dropColumnByUnquotedName('version')->create());
    }

    /**
     * @param callable(Table): Table $change
     */
    private function change(callable $change): void
    {
        $schemas = $this->connection->createSchemaManager();
        $table = $schemas->introspectTableByUnquotedName('membership');
        foreach ($this->platform->getAlterTableSQL($schemas->createComparator()->compareTables($table, $change($table))) as $sql) {
            $this->addSql($sql);
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261223180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Version the tenants and what a PATCH changes of a group, and find the recorded answers by resource and age';
    }

    public function up(Schema $schema): void
    {
        $this->change($schema, 'tenant', static fn(Table $table): Table => $table->edit()->addColumn(self::version('version'))->create());
        $this->change($schema, 'tenant_group', static fn(Table $table): Table => $table->edit()->addColumn(self::version('revision'))->create());
        $this->change($schema, 'idempotency_key', static fn(Table $table): Table => $table->edit()
            ->addColumn(Column::editor()->setUnquotedName('resource_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create())
            ->addIndex(Index::editor()->setUnquotedName('idempotency_key_created_at')->setUnquotedColumnNames('created_at')->create())
            ->create());
    }

    public function down(Schema $schema): void
    {
        $this->change($schema, 'idempotency_key', static fn(Table $table): Table => $table->edit()
            ->dropIndexByUnquotedName('idempotency_key_created_at')
            ->dropColumnByUnquotedName('resource_id')
            ->create());
        $this->change($schema, 'tenant_group', static fn(Table $table): Table => $table->edit()->dropColumnByUnquotedName('revision')->create());
        $this->change($schema, 'tenant', static fn(Table $table): Table => $table->edit()->dropColumnByUnquotedName('version')->create());
    }

    /**
     * @param non-empty-string $name
     */
    private static function version(string $name): Column
    {
        return Column::editor()->setUnquotedName($name)->setTypeName(Types::INTEGER)->setDefaultValue(1)->create();
    }

    /**
     * @param callable(Table): Table $change
     */
    private function change(Schema $schema, string $name, callable $change): void
    {
        $table = $schema->getTable($name);
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($table, $change($table))) as $sql) {
            $this->addSql($sql);
        }
    }
}

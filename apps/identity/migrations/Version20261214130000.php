<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261214130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fix the namespace and first operator of one cell and record bootstrap events';
    }

    public function up(Schema $schema): void
    {
        $cell = Table::editor()
            ->setUnquotedName('cell_bootstrap')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('singleton')->setTypeName(Types::BOOLEAN)->create(),
                Column::editor()->setUnquotedName('cell_namespace')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('token_hash')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('expires_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('operator_id')->setTypeName(UuidType::NAME)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('one_cell')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('singleton')->create(),
                Index::editor()->setUnquotedName('cell_operator')->setUnquotedColumnNames('operator_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()->setUnquotedName('cell_operator_id')
                    ->setUnquotedReferencingColumnNames('operator_id')
                    ->setUnquotedReferencedTableName('app_user')
                    ->setUnquotedReferencedColumnNames('principal_id')->create(),
            )->create();
        $audit = Table::editor()
            ->setUnquotedName('bootstrap_audit')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('event')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('occurred_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('principal_id')->setTypeName(UuidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('trace_id')->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
        foreach ([$cell, $audit] as $table) {
            foreach ($this->platform->getCreateTableSQL($table) as $sql) {
                $this->addSql($sql);
            }
        }
        $this->addSql('ALTER TABLE cell_bootstrap ADD CONSTRAINT cell_state CHECK (singleton AND ((token_hash IS NULL) <> (operator_id IS NULL)))');
        $this->addSql('REVOKE UPDATE, DELETE ON bootstrap_audit FROM identity_app, identity_system');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('bootstrap_audit'));
        $this->addSql($this->platform->getDropTableSQL('cell_bootstrap'));
    }
}

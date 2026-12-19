<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\MatchType;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261210155158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the example table under row-level security, with an optional parent in its tenant';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('example')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('parent_tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('parent_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('IDX_6EEC9B9F61780EC4727ACA70')->setUnquotedColumnNames('parent_tenant_id', 'parent_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_6EEC9B9F61780EC4727ACA70')
                    ->setUnquotedReferencingColumnNames('parent_tenant_id', 'parent_id')
                    ->setUnquotedReferencedTableName('example')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->setMatchType(MatchType::FULL)
                    ->create(),
            )
            ->create();

        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE example ADD CONSTRAINT example_parent_tenant CHECK (parent_tenant_id = tenant_id)');
        $this->addSql('ALTER TABLE example ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE example FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON example
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('example'));
    }
}

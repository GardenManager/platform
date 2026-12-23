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

final class Version20261223120000 extends AbstractMigration
{
    private const array TABLES = ['tenant_group', 'group_member'];

    public function getDescription(): string
    {
        return 'Keep the groups of each tenant and their members under row-level security';
    }

    public function up(Schema $schema): void
    {
        $group = Table::editor()
            ->setUnquotedName('tenant_group')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('description')->setTypeName(Types::STRING)->setLength(1000)->create(),
                Column::editor()->setUnquotedName('member_count')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('tenant_group_tenant_name')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'name')->create(),
                Index::editor()->setUnquotedName('IDX_7250A8F19033212A')->setUnquotedColumnNames('tenant_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_7250A8F19033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
            )
            ->create();
        $member = Table::editor()
            ->setUnquotedName('group_member')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('group_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('membership_id')->setTypeName(UlidType::NAME)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('group_member_group_membership')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'group_id', 'membership_id')->create(),
                Index::editor()->setUnquotedName('IDX_A36222A89033212A')->setUnquotedColumnNames('tenant_id')->create(),
                Index::editor()->setUnquotedName('IDX_A36222A89033212AFE54D947')->setUnquotedColumnNames('tenant_id', 'group_id')->create(),
                Index::editor()->setUnquotedName('IDX_A36222A89033212A1FB354CD')->setUnquotedColumnNames('tenant_id', 'membership_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_A36222A89033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_A36222A89033212AFE54D947')
                    ->setUnquotedReferencingColumnNames('tenant_id', 'group_id')
                    ->setUnquotedReferencedTableName('tenant_group')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_A36222A89033212A1FB354CD')
                    ->setUnquotedReferencingColumnNames('tenant_id', 'membership_id')
                    ->setUnquotedReferencedTableName('membership')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTablesSQL([$group, $member]) as $sql) {
            $this->addSql($sql);
        }

        foreach (self::TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(sprintf(<<<'SQL'
                CREATE POLICY tenant_isolation ON %s
                    USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                    WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                SQL, $table));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('group_member'));
        $this->addSql($this->platform->getDropTableSQL('tenant_group'));
    }
}

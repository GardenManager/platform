<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\MatchType;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261223210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the members and groups that the roles of each tenant are assigned to under row-level security';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('role_assignment')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('role_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('membership_tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('membership_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('group_tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('group_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('role_assignment_role_membership')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'role_id', 'membership_id')->create(),
                Index::editor()->setUnquotedName('role_assignment_role_group')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'role_id', 'group_id')->create(),
                Index::editor()->setUnquotedName('IDX_BFF12E969033212A')->setUnquotedColumnNames('tenant_id')->create(),
                Index::editor()->setUnquotedName('IDX_BFF12E969033212AD60322AC')->setUnquotedColumnNames('tenant_id', 'role_id')->create(),
                Index::editor()->setUnquotedName('IDX_BFF12E962AFFF2E31FB354CD')->setUnquotedColumnNames('membership_tenant_id', 'membership_id')->create(),
                Index::editor()->setUnquotedName('IDX_BFF12E9650807DCBFE54D947')->setUnquotedColumnNames('group_tenant_id', 'group_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_BFF12E969033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_BFF12E969033212AD60322AC')
                    ->setUnquotedReferencingColumnNames('tenant_id', 'role_id')
                    ->setUnquotedReferencedTableName('role')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_BFF12E962AFFF2E31FB354CD')
                    ->setUnquotedReferencingColumnNames('membership_tenant_id', 'membership_id')
                    ->setUnquotedReferencedTableName('membership')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->setMatchType(MatchType::FULL)
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_BFF12E9650807DCBFE54D947')
                    ->setUnquotedReferencingColumnNames('group_tenant_id', 'group_id')
                    ->setUnquotedReferencedTableName('tenant_group')
                    ->setUnquotedReferencedColumnNames('tenant_id', 'id')
                    ->setMatchType(MatchType::FULL)
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE role_assignment ADD CONSTRAINT role_assignment_membership_tenant CHECK (membership_tenant_id = tenant_id)');
        $this->addSql('ALTER TABLE role_assignment ADD CONSTRAINT role_assignment_group_tenant CHECK (group_tenant_id = tenant_id)');
        $this->addSql('ALTER TABLE role_assignment ADD CONSTRAINT role_assignment_assignee CHECK ((membership_id IS NULL) <> (group_id IS NULL))');
        $this->addSql('ALTER TABLE role_assignment ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE role_assignment FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON role_assignment
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('role_assignment'));
    }
}

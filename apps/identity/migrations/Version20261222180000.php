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

final class Version20261222180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the roles of each tenant, the default roles and those of its own, under row-level security';
    }

    public function up(Schema $schema): void
    {
        $role = Table::editor()
            ->setUnquotedName('role')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('default_role')->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('permissions')->setTypeName(Types::JSONB)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('role_tenant_name')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'name')->create(),
                Index::editor()->setUnquotedName('role_tenant_default_role')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'default_role')->create(),
                Index::editor()->setUnquotedName('IDX_57698A6A9033212A')->setUnquotedColumnNames('tenant_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_57698A6A9033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($role) as $sql) {
            $this->addSql($sql);
        }
        // A default role has neither a name nor permissions of its own, a role of the tenant's own has both.
        $this->addSql(<<<'SQL'
            ALTER TABLE role ADD CONSTRAINT role_kind CHECK (
                (default_role IS NULL AND name IS NOT NULL AND permissions IS NOT NULL)
                OR (default_role IS NOT NULL AND default_role IN ('administrator', 'auditor') AND name IS NULL AND permissions IS NULL)
            )
            SQL);

        $this->addSql('ALTER TABLE role ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE role FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON role
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // The commands that create a tenant run outside any tenant and give it the default roles, and no other.
        $this->addSql(<<<'SQL'
            CREATE POLICY role_creation ON role FOR INSERT
                WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NULL AND default_role IS NOT NULL)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('role'));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261226110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the tenants that were deleted, whose audit log only the operator of the cell reads';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('deleted_tenant')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('deleted_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('deleted_tenant_tenant')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id')->create())
            ->create();
        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE deleted_tenant ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE deleted_tenant FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON deleted_tenant
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // Only the purge, as the system role, forgets one.
        $this->addSql('REVOKE UPDATE, DELETE ON deleted_tenant FROM audit_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('deleted_tenant'));
    }
}

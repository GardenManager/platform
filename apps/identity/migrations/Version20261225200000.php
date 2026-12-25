<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261225200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a workflow provision a tenant for its founder, and keep one whose provisioning failed';
    }

    public function up(Schema $schema): void
    {
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant
                ->addColumn(Column::editor()->setUnquotedName('founder_id')->setTypeName(UuidType::NAME)->create())
                ->addColumn(Column::editor()->setUnquotedName('provisioning_run')->setTypeName(UlidType::NAME)->create())
                ->addIndex(Index::editor()->setUnquotedName('tenant_founder')->setUnquotedColumnNames('founder_id')->create())
                ->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('tenant_founder_id')
                        ->setUnquotedReferencingColumnNames('founder_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
        });
        $this->addSql('ALTER TABLE tenant DROP CONSTRAINT tenant_status_check');
        $this->addSql("ALTER TABLE tenant ADD CONSTRAINT tenant_status_check CHECK (status IN ('provisioning', 'failed', 'active', 'suspended', 'deleting'))");

        // The workflow creates the owner and the default roles inside the tenant.
        $this->addSql('DROP POLICY membership_creation ON membership');
        $this->addSql('DROP POLICY role_creation ON role');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE POLICY role_creation ON role FOR INSERT
                WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NULL AND default_role IS NOT NULL)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY membership_creation ON membership FOR INSERT
                WITH CHECK (
                    NULLIF(current_setting('app.tenant_id', true), '') IS NULL
                    AND user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                    AND role = 'owner'
                )
            SQL);
        $this->addSql('ALTER TABLE tenant DROP CONSTRAINT tenant_status_check');
        $this->addSql("ALTER TABLE tenant ADD CONSTRAINT tenant_status_check CHECK (status IN ('provisioning', 'active', 'suspended', 'deleting'))");
        $this->changeTenant($schema, static function (TableEditor $tenant): void {
            $tenant
                ->dropForeignKeyConstraintByUnquotedName('tenant_founder_id')
                ->dropIndexByUnquotedName('tenant_founder')
                ->dropColumnByUnquotedName('provisioning_run')
                ->dropColumnByUnquotedName('founder_id');
        });
    }

    private function changeTenant(Schema $schema, callable $change): void
    {
        $tenant = $schema->getTable('tenant');
        $editor = $tenant->edit();
        $change($editor);
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($tenant, $editor->create())) as $sql) {
            $this->addSql($sql);
        }
    }
}

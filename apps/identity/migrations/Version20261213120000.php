<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the organization table and the tenant table under row-level security';
    }

    public function up(Schema $schema): void
    {
        $organization = Table::editor()
            ->setUnquotedName('organization')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();

        $tenant = Table::editor()
            ->setUnquotedName('tenant')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('organization_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('status')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('IDX_4E59C46232C8A3DE')->setUnquotedColumnNames('organization_id')->create())
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_4E59C46232C8A3DE')
                    ->setUnquotedReferencingColumnNames('organization_id')
                    ->setUnquotedReferencedTableName('organization')
                    ->setUnquotedReferencedColumnNames('id')
                    ->create(),
            )
            ->create();

        foreach ([...$this->platform->getCreateTableSQL($organization), ...$this->platform->getCreateTableSQL($tenant)] as $sql) {
            $this->addSql($sql);
        }

        $this->addSql("ALTER TABLE tenant ADD CONSTRAINT tenant_status_check CHECK (status IN ('provisioning', 'active', 'suspended', 'deleting'))");
        $this->addSql('ALTER TABLE tenant ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE tenant FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON tenant
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('tenant'));
        $this->addSql($this->platform->getDropTableSQL('organization'));
    }
}

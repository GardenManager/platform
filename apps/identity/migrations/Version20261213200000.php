<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261213200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark personal organizations, let a tenant be inserted outside any tenant and store the idempotency keys';
    }

    public function up(Schema $schema): void
    {
        $organization = $schema->getTable('organization');
        $personal = $organization->edit()
            ->addColumn(Column::editor()->setUnquotedName('personal_principal_id')->setTypeName(UuidType::NAME)->setNotNull(false)->create())
            ->addIndex(Index::editor()->setUnquotedName('organization_personal_principal_id')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('personal_principal_id')->create())
            ->create();
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($organization, $personal)) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_creation ON tenant FOR INSERT
                WITH CHECK (NULLIF(current_setting('app.tenant_id', true), '') IS NULL)
            SQL);

        $idempotencyKey = Table::editor()
            ->setUnquotedName('idempotency_key')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UuidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('principal')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('idempotency_key')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('fingerprint')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('response_status')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('response_headers')->setTypeName(Types::JSON)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('response_body')->setTypeName(Types::TEXT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
        foreach ($this->platform->getCreateTableSQL($idempotencyKey) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql("ALTER TABLE idempotency_key ALTER COLUMN tenant_id SET DEFAULT NULLIF(current_setting('app.tenant_id', true), '')::uuid");
        $this->addSql('ALTER TABLE idempotency_key ADD CONSTRAINT idempotency_key_unique UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key)');
        $this->addSql('ALTER TABLE idempotency_key ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE idempotency_key FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON idempotency_key
                USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('idempotency_key'));
        $this->addSql('DROP POLICY tenant_creation ON tenant');

        $organization = $schema->getTable('organization');
        $withoutPersonal = $organization->edit()
            ->dropIndexByUnquotedName('organization_personal_principal_id')
            ->dropColumnByUnquotedName('personal_principal_id')
            ->create();
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($organization, $withoutPersonal)) as $sql) {
            $this->addSql($sql);
        }
    }
}

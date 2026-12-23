<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261223190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the idempotency keys with their recorded answers, of a tenant or of no tenant';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('idempotency_key')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('principal')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('idempotency_key')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('fingerprint')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('response_status')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('response_headers')->setTypeName(Types::JSON)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('response_body')->setTypeName(Types::TEXT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('resource_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('idempotency_key_created_at')->setUnquotedColumnNames('created_at')->create(),
                Index::editor()->setUnquotedName('idempotency_key_resource_id')->setUnquotedColumnNames('resource_id')->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql("ALTER TABLE idempotency_key ALTER COLUMN tenant_id SET DEFAULT NULLIF(current_setting('app.tenant_id', true), '')::uuid");
        $this->addSql('ALTER TABLE idempotency_key ADD CONSTRAINT idempotency_key_unique UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key)');
        $this->addSql('ALTER TABLE idempotency_key ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE idempotency_key FORCE ROW LEVEL SECURITY');
        // A key of a request outside every tenant shows only there.
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON idempotency_key
                USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('idempotency_key'));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261221130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the events that the projector of the authorization tuples consumed in the inbox, of a tenant or of no tenant';
    }

    public function up(Schema $schema): void
    {
        $inbox = Table::editor()
            ->setUnquotedName('inbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('processed_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('inbox_processed')->setUnquotedColumnNames('processed_at')->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($inbox) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('ALTER TABLE inbox ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE inbox FORCE ROW LEVEL SECURITY');
        // An event of no tenant, a fact of the cell, shows only outside every tenant.
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON inbox
                USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // Only the consumer, as the system role, deletes an event past the retention.
        $this->addSql('REVOKE UPDATE, DELETE ON inbox FROM identity_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('inbox'));
    }
}

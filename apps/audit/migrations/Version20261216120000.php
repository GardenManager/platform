<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record every partition of the audit log that the partition job creates or drops, which only the owner may write';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('audit_partition_change')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('action')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('partition_name')->setTypeName(Types::STRING)->setLength(63)->create(),
                Column::editor()->setUnquotedName('first_day')->setTypeName(Types::DATE_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('retention_months')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('occurred_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('trace_id')->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('REVOKE INSERT, UPDATE, DELETE ON audit_partition_change FROM audit_app, audit_system');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('audit_partition_change'));
    }
}

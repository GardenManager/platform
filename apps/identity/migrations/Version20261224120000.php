<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Leave the audit of the bootstrap to the audit log of the cell';
    }

    public function up(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('bootstrap_audit'));
    }

    public function down(Schema $schema): void
    {
        $audit = Table::editor()
            ->setUnquotedName('bootstrap_audit')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('event')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('occurred_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('principal_id')->setTypeName(UuidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('trace_id')->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();
        foreach ($this->platform->getCreateTableSQL($audit) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('REVOKE UPDATE, DELETE ON bootstrap_audit FROM identity_app, identity_system');
    }
}

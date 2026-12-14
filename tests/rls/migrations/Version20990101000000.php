<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20990101000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('missing_policy')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->create();

        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE missing_policy ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE missing_policy FORCE ROW LEVEL SECURITY');
    }
}

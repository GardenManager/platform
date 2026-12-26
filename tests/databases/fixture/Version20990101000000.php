<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20990101000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Take long enough for make test-databases to see the old pods serve meanwhile';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SELECT pg_sleep(15)');
        foreach ($this->platform->getCreateTableSQL(
            Table::editor()
                ->setUnquotedName('check_pending')
                ->setColumns(Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->create())
                ->create(),
        ) as $sql) {
            $this->addSql($sql);
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20990102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fail, for make test-databases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SELECT 1 / 0');
    }
}

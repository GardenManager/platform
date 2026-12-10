<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210155158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the example table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
                CREATE TABLE example (
                    id UUID NOT NULL,
                    tenant_id UUID NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    PRIMARY KEY (id)
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE example');
    }
}

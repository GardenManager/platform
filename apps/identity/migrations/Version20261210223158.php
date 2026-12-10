<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210223158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the app_user table of the user records';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
                CREATE TABLE app_user (
                    principal_id UUID NOT NULL,
                    display_name VARCHAR(255) DEFAULT NULL,
                    email VARCHAR(320) DEFAULT NULL,
                    created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                    updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                    PRIMARY KEY (principal_id)
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE app_user');
    }
}

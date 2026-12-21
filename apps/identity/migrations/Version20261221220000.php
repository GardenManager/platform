<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow the member role of a membership beside the owner';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE membership DROP CONSTRAINT membership_role_check');
        $this->addSql("ALTER TABLE membership ADD CONSTRAINT membership_role_check CHECK (role IN ('owner', 'member'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE membership DROP CONSTRAINT membership_role_check');
        $this->addSql("ALTER TABLE membership ADD CONSTRAINT membership_role_check CHECK (role IN ('owner'))");
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an entry of the audit log name no single resource, as the read of a list';
    }

    public function up(Schema $schema): void
    {
        // The schema API reads no partitioned table.
        $this->addSql('ALTER TABLE audit_entry ALTER COLUMN resource_id DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audit_entry ALTER COLUMN resource_id SET NOT NULL');
    }
}

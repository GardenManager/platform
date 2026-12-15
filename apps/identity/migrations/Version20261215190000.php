<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the payload of the outbox as the JSON text the emitter wrote, which the relay publishes unchanged';
    }

    public function up(Schema $schema): void
    {
        $this->changePayload(Types::JSONB, Types::JSON);
    }

    public function down(Schema $schema): void
    {
        $this->changePayload(Types::JSON, Types::JSONB);
    }

    /**
     * Only the column that changes: the schema_filter of dev leaves the outbox out of $schema, and an introspected
     * jsonb column compares equal to json.
     */
    private function changePayload(string $from, string $to): void
    {
        $outbox = static fn(string $type): Table => Table::editor()
            ->setUnquotedName('outbox')
            ->setColumns(Column::editor()->setUnquotedName('payload')->setTypeName($type)->create())
            ->create();
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($outbox($from), $outbox($to))) as $sql) {
            $this->addSql($sql);
        }
    }
}

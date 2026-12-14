<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261214190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store pending CloudEvents in the tenant outbox';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('outbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('aggregatetype')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('aggregateid')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('aggregate_version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('payload')->setTypeName(Types::JSONB)->create(),
                Column::editor()->setUnquotedName('traceparent')->setTypeName(Types::STRING)->setLength(55)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('published_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(Index::editor()->setUnquotedName('outbox_pending')->setUnquotedColumnNames('id')->setPredicate('published_at IS NULL')->create())
            ->create();

        foreach ($this->platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE outbox ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE outbox FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON outbox
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        // Only the relay, as the system role, marks or deletes an event.
        $this->addSql('REVOKE UPDATE, DELETE ON outbox FROM skeleton_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('outbox'));
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use LogicException;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class Version20261215160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the audit entries of each tenant in monthly partitions that the app and system roles cannot change';
    }

    public function up(Schema $schema): void
    {
        $table = Table::editor()
            ->setUnquotedName('audit_entry')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('occurred_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('source_event_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('actor')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('on_behalf_of')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('action')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('resource_type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('resource_id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('before_values')->setTypeName(Types::JSONB)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('after_values')->setTypeName(Types::JSONB)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('trace_id')->setTypeName(Types::STRING)->setLength(32)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id', 'occurred_at')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('audit_entry_source_event')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'source_event_id', 'occurred_at')->create(),
                Index::editor()->setUnquotedName('audit_entry_occurred')->setUnquotedColumnNames('tenant_id', 'occurred_at', 'id')->create(),
                Index::editor()->setUnquotedName('audit_entry_actor')->setUnquotedColumnNames('tenant_id', 'actor', 'occurred_at')->create(),
                Index::editor()->setUnquotedName('audit_entry_resource')->setUnquotedColumnNames('tenant_id', 'resource_type', 'resource_id', 'occurred_at')->create(),
            )
            ->create();

        $statements = $this->platform->getCreateTableSQL($table);
        $create = array_shift($statements);
        if (null === $create || !str_starts_with($create, 'CREATE TABLE audit_entry ')) {
            throw new LogicException('Expected the CREATE TABLE statement of audit_entry first.');
        }
        // The schema API knows no partitioning.
        $this->addSql($create . ' PARTITION BY RANGE (occurred_at)');
        foreach ($statements as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('ALTER TABLE audit_entry ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE audit_entry FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON audit_entry
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        $this->addSql('REVOKE UPDATE, DELETE ON audit_entry FROM audit_app, audit_system');

        // A partition has neither the row-level security nor the grants of its parent, only its indexes.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION audit_entry_create_partition(any_day date) RETURNS text
                LANGUAGE plpgsql
                SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
                SET timezone = 'UTC'
            AS $function$
            DECLARE
                first_day date := date_trunc('month', any_day)::date;
                partition_name text := 'audit_entry_' || to_char(first_day, 'YYYY_MM');
                existing regclass;
            BEGIN
                -- A concurrent call waits here and then finds the partition; reads and inserts go on.
                LOCK TABLE public.audit_entry IN SHARE UPDATE EXCLUSIVE MODE;
                existing := to_regclass('public.' || quote_ident(partition_name));
                IF existing IS NOT NULL THEN
                    IF NOT EXISTS (SELECT FROM pg_inherits WHERE inhrelid = existing AND inhparent = 'public.audit_entry'::regclass) THEN
                        RAISE EXCEPTION 'public.% exists but is no partition of public.audit_entry', partition_name;
                    END IF;
                    RETURN partition_name;
                END IF;
                EXECUTE format(
                    'CREATE TABLE public.%I PARTITION OF public.audit_entry FOR VALUES FROM (%L) TO (%L)',
                    partition_name, first_day::timestamptz, (first_day + interval '1 month')::timestamptz
                );
                EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', partition_name);
                EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', partition_name);
                EXECUTE format($policy$
                    CREATE POLICY tenant_isolation ON public.%I
                        USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                        WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                    $policy$, partition_name);
                EXECUTE format('REVOKE UPDATE, DELETE ON public.%I FROM audit_app, audit_system', partition_name);
                RETURN partition_name;
            END
            $function$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION audit_entry_create_partition(date) FROM PUBLIC');

        $this->addSql("SELECT audit_entry_create_partition((now() AT TIME ZONE 'UTC')::date)");
        $this->addSql("SELECT audit_entry_create_partition((now() AT TIME ZONE 'UTC' + interval '1 month')::date)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION audit_entry_create_partition(date)');
        $this->addSql($this->platform->getDropTableSQL('audit_entry'));
    }
}

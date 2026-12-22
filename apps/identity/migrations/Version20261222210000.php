<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261222210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the invitations of each tenant under row-level security and find one by the exact hash of its token';
    }

    public function up(Schema $schema): void
    {
        $invitation = Table::editor()
            ->setUnquotedName('invitation')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('inviter_id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('email')->setTypeName(Types::STRING)->setLength(254)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('token_hash')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('status')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('expires_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('invitation_tenant_email')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'email')->create(),
                Index::editor()->setUnquotedName('invitation_token')->setUnquotedColumnNames('token_hash')->create(),
                Index::editor()->setUnquotedName('invitation_inviter')->setUnquotedColumnNames('inviter_id')->create(),
                Index::editor()->setUnquotedName('IDX_F11D61A29033212A')->setUnquotedColumnNames('tenant_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_F11D61A29033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('invitation_inviter_id')
                    ->setUnquotedReferencingColumnNames('inviter_id')
                    ->setUnquotedReferencedTableName('app_user')
                    ->setUnquotedReferencedColumnNames('principal_id')
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($invitation) as $sql) {
            $this->addSql($sql);
        }
        // An open invitation has an address, a closed one has none.
        $this->addSql(<<<'SQL'
            ALTER TABLE invitation ADD CONSTRAINT invitation_state CHECK (
                (status = 'pending' AND email IS NOT NULL) OR (status IN ('accepted', 'revoked') AND email IS NULL)
            )
            SQL);

        $this->addSql('ALTER TABLE invitation ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE invitation FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON invitation
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);

        // The lookup runs as the owner, whom FORCE ROW LEVEL SECURITY binds too; the app role may only call it.
        $this->addSql('CREATE POLICY token_lookup ON invitation FOR SELECT TO identity_owner USING (true)');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION invitation_by_token_hash(presented_hash text)
                RETURNS TABLE (tenant_id uuid, id uuid, status text, expires_at timestamptz)
                LANGUAGE sql
                STABLE
                STRICT
                SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp
            AS $function$
                SELECT i.tenant_id, i.id, i.status, i.expires_at
                FROM public.invitation i
                WHERE i.token_hash = presented_hash
            $function$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION invitation_by_token_hash(text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION invitation_by_token_hash(text) TO identity_app');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION invitation_by_token_hash(text)');
        $this->addSql($this->platform->getDropTableSQL('invitation'));
    }
}

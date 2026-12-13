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

final class Version20261213210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the membership table, which its tenant and its own user see, and show a user the tenants of their memberships';
    }

    public function up(Schema $schema): void
    {
        $membership = Table::editor()
            ->setUnquotedName('membership')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('user_id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('role')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('tenant_id', 'id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('membership_tenant_user')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('tenant_id', 'user_id')->create(),
                Index::editor()->setUnquotedName('membership_user')->setUnquotedColumnNames('user_id')->create(),
                Index::editor()->setUnquotedName('IDX_86FFD2859033212A')->setUnquotedColumnNames('tenant_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_86FFD2859033212A')
                    ->setUnquotedReferencingColumnNames('tenant_id')
                    ->setUnquotedReferencedTableName('tenant')
                    ->setUnquotedReferencedColumnNames('tenant_id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('membership_user_id')
                    ->setUnquotedReferencingColumnNames('user_id')
                    ->setUnquotedReferencedTableName('app_user')
                    ->setUnquotedReferencedColumnNames('principal_id')
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($membership) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql("ALTER TABLE membership ADD CONSTRAINT membership_role_check CHECK (role IN ('owner'))");
        $this->addSql('ALTER TABLE membership ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE membership FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY tenant_isolation ON membership
                USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY principal_access ON membership FOR SELECT
                USING (
                    NULLIF(current_setting('app.tenant_id', true), '') IS NULL
                    AND user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY membership_creation ON membership FOR INSERT
                WITH CHECK (
                    NULLIF(current_setting('app.tenant_id', true), '') IS NULL
                    AND user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                    AND role = 'owner'
                )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY principal_access ON tenant FOR SELECT
                USING (
                    NULLIF(current_setting('app.tenant_id', true), '') IS NULL
                    AND EXISTS (
                        SELECT FROM membership
                        WHERE membership.tenant_id = tenant.tenant_id
                            AND membership.user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                    )
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP POLICY principal_access ON tenant');
        $this->addSql($this->platform->getDropTableSQL('membership'));
    }
}

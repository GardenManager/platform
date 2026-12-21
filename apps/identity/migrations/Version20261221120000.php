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

final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the admins of each organization';
    }

    public function up(Schema $schema): void
    {
        $admin = Table::editor()
            ->setUnquotedName('organization_admin')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('organization_id')->setTypeName(UlidType::NAME)->create(),
                Column::editor()->setUnquotedName('user_id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('organization_admin_organization_user')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('organization_id', 'user_id')->create(),
                Index::editor()->setUnquotedName('organization_admin_user')->setUnquotedColumnNames('user_id')->create(),
                Index::editor()->setUnquotedName('IDX_689EBB132C8A3DE')->setUnquotedColumnNames('organization_id')->create(),
            )
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('FK_689EBB132C8A3DE')
                    ->setUnquotedReferencingColumnNames('organization_id')
                    ->setUnquotedReferencedTableName('organization')
                    ->setUnquotedReferencedColumnNames('id')
                    ->create(),
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('organization_admin_user_id')
                    ->setUnquotedReferencingColumnNames('user_id')
                    ->setUnquotedReferencedTableName('app_user')
                    ->setUnquotedReferencedColumnNames('principal_id')
                    ->create(),
            )
            ->create();
        foreach ($this->platform->getCreateTableSQL($admin) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('organization_admin'));
    }
}

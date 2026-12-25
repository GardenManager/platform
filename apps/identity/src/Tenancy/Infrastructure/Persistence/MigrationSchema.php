<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\Migrations\Provider\SchemaProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * The schema of the mapping that make migrate-diff compares the database with, and the foreign keys between modules,
 * which no association maps: without them the diff would drop them.
 */
final readonly class MigrationSchema implements SchemaProvider
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function createSchema(): Schema
    {
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        usort($metadata, static fn(ClassMetadata $a, ClassMetadata $b): int => $a->getTableName() <=> $b->getTableName());

        return self::withForeignKeysBetweenModules(new SchemaTool($this->entityManager)->getSchemaFromMetadata($metadata));
    }

    /**
     * The schema with the foreign keys between modules added: memberships, organization admins, invitations, the
     * founders of tenants and the operator reference the User module.
     */
    public static function withForeignKeysBetweenModules(Schema $schema): Schema
    {
        return $schema->edit()
            ->modifyTableByUnquotedName('cell_bootstrap', static function (TableEditor $cell): void {
                $cell->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('cell_operator_id')
                        ->setUnquotedReferencingColumnNames('operator_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
            })
            ->modifyTableByUnquotedName('invitation', static function (TableEditor $invitation): void {
                $invitation->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('invitation_inviter_id')
                        ->setUnquotedReferencingColumnNames('inviter_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
            })
            ->modifyTableByUnquotedName('membership', static function (TableEditor $membership): void {
                $membership->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('membership_user_id')
                        ->setUnquotedReferencingColumnNames('user_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
            })
            ->modifyTableByUnquotedName('organization_admin', static function (TableEditor $admin): void {
                $admin->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('organization_admin_user_id')
                        ->setUnquotedReferencingColumnNames('user_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
            })
            ->modifyTableByUnquotedName('tenant', static function (TableEditor $tenant): void {
                $tenant->addForeignKeyConstraint(
                    ForeignKeyConstraint::editor()
                        ->setUnquotedName('tenant_founder_id')
                        ->setUnquotedReferencingColumnNames('founder_id')
                        ->setUnquotedReferencedTableName('app_user')
                        ->setUnquotedReferencedColumnNames('principal_id')
                        ->create(),
                );
            })
            ->create();
    }
}

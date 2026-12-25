<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableEditor;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\MigrationSchema;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The foreign keys between modules that MigrationSchema adds to the schema of the mapping are those the migrations
 * created in identity_test, so make migrate-diff keeps them. The schema of the mapping itself is not built here:
 * SchemaTool triggers a deprecation of ORM 3.8 without its schema editor API.
 */
#[CoversClass(MigrationSchema::class)]
final class MigrationSchemaTest extends KernelTestCase
{
    public function testTheMigratedTablesHaveExactlyTheForeignKeysThatAreAdded(): void
    {
        [$database, $comparator] = $this->introspect();
        $mapped = $database->edit()->modifyTableByUnquotedName('membership', static function (TableEditor $membership): void {
            $membership->dropForeignKeyConstraintByUnquotedName('membership_user_id');
        })->modifyTableByUnquotedName('cell_bootstrap', static function (TableEditor $cell): void {
            $cell->dropForeignKeyConstraintByUnquotedName('cell_operator_id');
        })->modifyTableByUnquotedName('organization_admin', static function (TableEditor $admin): void {
            $admin->dropForeignKeyConstraintByUnquotedName('organization_admin_user_id');
        })->modifyTableByUnquotedName('invitation', static function (TableEditor $invitation): void {
            $invitation->dropForeignKeyConstraintByUnquotedName('invitation_inviter_id');
        })->modifyTableByUnquotedName('tenant', static function (TableEditor $tenant): void {
            $tenant->dropForeignKeyConstraintByUnquotedName('tenant_founder_id');
        })->create();

        $added = MigrationSchema::withForeignKeysBetweenModules($mapped);

        self::assertTrue($comparator->compareTables($database->getTable('cell_bootstrap'), $added->getTable('cell_bootstrap'))->isEmpty());
        self::assertFalse($comparator->compareTables($database->getTable('organization_admin'), $mapped->getTable('organization_admin'))->isEmpty());
        self::assertTrue($comparator->compareTables($database->getTable('organization_admin'), $added->getTable('organization_admin'))->isEmpty());
        self::assertFalse($comparator->compareTables($database->getTable('invitation'), $mapped->getTable('invitation'))->isEmpty());
        self::assertTrue($comparator->compareTables($database->getTable('invitation'), $added->getTable('invitation'))->isEmpty());
        self::assertFalse($comparator->compareTables($database->getTable('tenant'), $mapped->getTable('tenant'))->isEmpty());
        self::assertTrue($comparator->compareTables($database->getTable('tenant'), $added->getTable('tenant'))->isEmpty());
        self::assertFalse($comparator->compareTables($database->getTable('membership'), $mapped->getTable('membership'))->isEmpty());
        self::assertTrue($comparator->compareTables($database->getTable('membership'), $added->getTable('membership'))->isEmpty());
    }

    /**
     * @return array{Schema, Comparator}
     */
    private function introspect(): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return $transaction->run(static function () use ($connection): array {
            $schemaManager = $connection->createSchemaManager();

            return [$schemaManager->introspectSchema(), $schemaManager->createComparator(new ComparatorConfig()->withReportModifiedIndexes(false))];
        });
    }
}

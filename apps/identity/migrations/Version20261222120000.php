<?php

declare(strict_types=1);

namespace GardenManager\Identity\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Show a user outside any tenant also the tenants of the organizations they administer';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER POLICY principal_access ON tenant
                USING (
                    NULLIF(current_setting('app.tenant_id', true), '') IS NULL
                    AND (
                        EXISTS (
                            SELECT FROM membership
                            WHERE membership.tenant_id = tenant.tenant_id
                                AND membership.user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                        )
                        OR EXISTS (
                            SELECT FROM organization_admin
                            WHERE organization_admin.organization_id = tenant.organization_id
                                AND organization_admin.user_id = NULLIF(current_setting('app.principal_id', true), '')::uuid
                        )
                    )
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER POLICY principal_access ON tenant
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
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\Authorization;

use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Application\Query\ListCellAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Application\Query\ListDeletedTenantAuditEntriesQuery;
use GardenManager\Audit\Tests\Fixture\Authorization\DeclaredPermissions;
use GardenManager\Audit\Tests\Fixture\Http\ApiRequests;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The permission checks of audit against the OpenFGA of the test run.
 */
#[CoversClass(OpenFgaPermissionChecker::class)]
final class PermissionCheckTest extends WebTestCase
{
    use ApiRequests;

    private ?string $apiUrl = null;

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
        parent::tearDown();
    }

    public function testWithOpenFgaUnreachableEveryMessageThatRequiresAPermissionIsDeniedWithAnErrorLog(): void
    {
        self::assertSame([ListAuditEntriesQuery::class, ListCellAuditEntriesQuery::class, ListDeletedTenantAuditEntriesQuery::class], DeclaredPermissions::messages(), 'Every message of audit that requires a permission is requested.');
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = 'http://127.0.0.1:9';
        $client = self::createClient();
        $user = TestUser::create();

        $problem = self::call($client, 'GET', sprintf('/v1/tenants/%s/audit-entries', new Ulid()), $user->accessToken);

        self::assertResponseStatusCodeSame(503);
        self::assertSame('service-unavailable', $problem['type'] ?? null);
        $errors = CapturedLog::messages('error');
        self::assertCount(1, $errors);
        self::assertStringStartsWith(sprintf('OpenFGA did not answer whether %s holds can_view_tenant on tenant:', $user->principal), $errors[0], 'The membership gate asks before the query.');

        foreach (['/v1/cell/audit-entries', sprintf('/v1/cell/deleted-tenants/%s/audit-entries', new Ulid())] as $path) {
            CapturedLog::clear();
            self::call($client, 'GET', $path, $user->accessToken);

            self::assertResponseStatusCodeSame(503);
            self::assertSame([sprintf('OpenFGA did not answer whether %s holds can_view_audit_log on cell:%s, which denies it.', $user->principal, is_string($_SERVER['CELL_NAMESPACE'] ?? null) ? $_SERVER['CELL_NAMESPACE'] : '')], CapturedLog::messages('error'));
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Audit\Tests\Fixture\Http\ApiRequests;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use GardenManager\Platform\Authz\Membership\CheckedTenantMembership;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The membership gate of audit against the OpenFGA of the test run, in front of the audit log of a tenant.
 */
#[CoversClass(TenantResolver::class)]
#[CoversClass(CheckedTenantMembership::class)]
final class MembershipGateTest extends WebTestCase
{
    use ApiRequests;

    private KernelBrowser $client;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->tenant = new Ulid();
    }

    public function testAMemberReadsTheAuditLogAndANonMemberGetsTheProblemOfTheGateAtTheSameUrl(): void
    {
        $member = TestUser::create();
        $stranger = TestUser::create();
        foreach ([$member, $stranger] as $user) {
            TestUser::allow(self::getContainer(), $user->principal, 'can_view_audit_log', $this->tenant);
        }
        TestUser::member(self::getContainer(), $member->principal, $this->tenant);

        self::assertSame([], self::call($this->client, 'GET', $this->auditLog(), $member->accessToken)['items'] ?? null);
        $problem = self::call($this->client, 'GET', $this->auditLog(), $stranger->accessToken);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => 'tenant-access-revoked', 'title' => 'Tenant access revoked', 'status' => 403, 'detail' => 'You are no member of this tenant.'], $problem);
    }

    public function testAnAdminOfTheOrganizationReadsTheAuditLogWithoutAMembership(): void
    {
        $admin = TestUser::create();
        TestUser::organizationAdmin(self::getContainer(), $admin->principal, $this->tenant);

        self::assertSame([], self::call($this->client, 'GET', $this->auditLog(), $admin->accessToken)['items'] ?? null);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAnUnknownTenantAnswersAsATenantOfOthersWithoutAStatement(): void
    {
        $user = TestUser::create();
        TestUser::member(self::getContainer(), TestUser::create()->principal, $this->tenant);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->close();

        $this->client->disableReboot();
        $answers = [];
        foreach ([$this->tenant, new Ulid()] as $tenant) {
            $this->client->request('GET', $this->auditLog($tenant), server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $user->accessToken]);
            $answers[] = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Content-Type'), $this->client->getResponse()->getContent()];
        }

        self::assertSame(403, $answers[0][0]);
        self::assertSame($answers[0], $answers[1]);
        self::assertFalse($connection->isConnected(), 'No statement reached PostgreSQL.');
    }

    private function auditLog(?Ulid $tenant = null): string
    {
        return sprintf('/v1/tenants/%s/audit-entries', $tenant ?? $this->tenant);
    }
}

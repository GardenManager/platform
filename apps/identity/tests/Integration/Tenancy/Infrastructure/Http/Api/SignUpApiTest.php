<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\SignUpCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\SignUpProcessor;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\FailAfterTenantInsert;
use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/me/sign-up, with access tokens of the stub provider.
 */
#[CoversClass(SignUpProcessor::class)]
#[CoversClass(SignUpCommandHandler::class)]
final class SignUpApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    public function testTheFirstSignUpCreatesOnePersonalOrganizationAndOneTenantThatIsProvisioned(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['name' => 'Alice Example', 'email' => 'alice@example.com', 'email_verified' => true]);
        self::startSession($client, $token);

        $organization = self::call($client, 'POST', '/v1/me/sign-up', $token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id', 'name', 'personal', 'createdAt'], array_keys($organization));
        self::assertSame('Alice Example', $organization['name'] ?? null);
        self::assertTrue($organization['personal'] ?? null);
        self::assertIsString($organization['id'] ?? null);
        $stored = TenancyRows::personalOrganizationsOf(self::principalIdOf($subject));
        self::assertSame([['id' => Ulid::fromString($organization['id'])->toRfc4122(), 'name' => 'Alice Example']], $stored);
        $tenants = TenancyRows::tenantsOf($stored[0]['id']);
        self::assertCount(1, $tenants);
        self::assertSame(['name' => 'Alice Example', 'status' => 'provisioning'], ['name' => $tenants[0]['name'], 'status' => $tenants[0]['status']]);

        $tenantId = Ulid::fromString($tenants[0]['tenant_id'])->toBase32();
        Provisioning::complete(self::getContainer(), Ulid::fromString($tenantId));
        self::assertSame(['tenantId' => $tenantId], self::call($client, 'GET', sprintf('/v1/tenants/%s/tenancy-probe', $tenantId), $token));
        self::assertResponseStatusCodeSame(200);
    }

    protected function tearDown(): void
    {
        FailAfterTenantInsert::$armed = false;
        self::selfSignUp(true);
        parent::tearDown();
    }

    public function testThePrincipalOwnsTheTenantOfItsSignUpAndFindsItAmongItsTenants(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['name' => 'Gail Example', 'email' => 'gail@example.com', 'email_verified' => true]);
        self::startSession($client, $token);

        $organization = self::signUp($client, $token);

        self::assertIsString($organization['id'] ?? null);
        $tenants = TenancyRows::tenantsOf(Ulid::fromString($organization['id'])->toRfc4122());
        self::assertCount(1, $tenants);
        self::assertSame([['user_id' => self::principalIdOf($subject)->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenants[0]['tenant_id']));
        self::assertSame(
            ['items' => [['id' => Ulid::fromString($tenants[0]['tenant_id'])->toBase32(), 'name' => 'Gail Example', 'status' => 'active', 'access' => 'member']], 'next' => null, 'previous' => null],
            self::call($client, 'GET', '/v1/me/tenants', $token),
        );
    }

    public function testASignUpBeforeTheLoginHookIsANotFoundProblemAndCreatesNothing(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $counts = [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()];

        $problem = self::call($client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken($subject, ['email' => 'hal@example.com', 'email_verified' => true]));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame($counts, [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()]);
    }

    public function testAFailureAfterTheTenantIsWrittenLeavesNoOrganizationTenantOrMembership(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['email' => 'ivy@example.com', 'email_verified' => true]);
        self::startSession($client, $token);
        $counts = [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()];
        FailAfterTenantInsert::$armed = true;

        self::call($client, 'POST', '/v1/me/sign-up', $token);

        self::assertResponseStatusCodeSame(500);
        self::assertSame([], TenancyRows::personalOrganizationsOf(self::principalIdOf($subject)));
        self::assertSame($counts, [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()]);
    }

    public function testRepeatingTheSignUpAnswersTheSameOrganizationAndCreatesNothingMore(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['name' => 'Bob Example', 'email_verified' => true, 'email' => 'bob@example.com']);
        self::startSession($client, $token);

        $first = self::call($client, 'POST', '/v1/me/sign-up', $token);
        $counts = [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()];
        $second = self::call($client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken($subject, ['name' => 'Bob Renamed', 'email_verified' => true]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $second);
        self::assertSame($counts, [TenancyRows::organizations(), TenancyRows::tenants(), TenancyRows::memberships()]);
        self::assertCount(1, TenancyRows::personalOrganizationsOf(self::principalIdOf($subject)));
    }

    /**
     * @param array<string, mixed> $verification
     */
    #[TestWith([['email_verified' => false]])]
    #[TestWith([[]])]
    #[TestWith([['email_verified' => 'true']])]
    public function testAnEmailThatIsNotVerifiedIsRefusedAndNothingIsPersisted(array $verification): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $organizations = TenancyRows::organizations();
        $tenants = TenancyRows::tenants();

        $problem = self::call($client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken($subject, ['name' => 'Carol Example', 'email' => 'carol@example.com', ...$verification]));

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('email-not-verified', $problem['type'] ?? null);
        self::assertSame('Email not verified', $problem['title'] ?? null);
        self::assertSame([], TenancyRows::personalOrganizationsOf(self::principalIdOf($subject)));
        self::assertSame([$organizations, $tenants], [TenancyRows::organizations(), TenancyRows::tenants()]);
    }

    public function testAVerifiedFlagWithoutAnEmailIsNoVerifiedEmail(): void
    {
        $client = self::createClient();

        $problem = self::call($client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email_verified' => true]));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('email-not-verified', $problem['type'] ?? null);
    }

    public function testAnInviteOnlyCellRefusesTheSignUp(): void
    {
        self::selfSignUp(false);
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $organizations = TenancyRows::organizations();

        $problem = self::call($client, 'POST', '/v1/me/sign-up', StubOidcProvider::accessToken($subject, ['email' => 'dana@example.com', 'email_verified' => true]));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('self-signup-disabled', $problem['type'] ?? null);
        self::assertSame($organizations, TenancyRows::organizations());
    }

    public function testAPrincipalThatSignedUpKeepsItsOrganizationOnceTheCellIsInviteOnly(): void
    {
        $client = self::createClient();
        $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'erin@example.com', 'email_verified' => true]);
        self::startSession($client, $token);
        $organization = self::call($client, 'POST', '/v1/me/sign-up', $token);

        self::selfSignUp(false);

        self::assertSame($organization, self::call($client, 'POST', '/v1/me/sign-up', $token));
        self::assertResponseStatusCodeSame(200);
    }

    public function testWithoutADisplayNameBothAreNamedAfterTheEmail(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['email' => 'frank@example.com', 'email_verified' => true]);
        self::startSession($client, $token);

        $organization = self::call($client, 'POST', '/v1/me/sign-up', $token);

        self::assertSame('frank@example.com', $organization['name'] ?? null);
        self::assertSame('frank@example.com', TenancyRows::tenantsOf(TenancyRows::personalOrganizationsOf(self::principalIdOf($subject))[0]['id'] ?? '')[0]['name'] ?? null);
    }

    public function testWithoutATokenItIsUnauthenticated(): void
    {
        $client = self::createClient();

        self::assertSame('unauthenticated', self::call($client, 'POST', '/v1/me/sign-up')['type'] ?? null);
        self::assertResponseStatusCodeSame(401);
    }
}

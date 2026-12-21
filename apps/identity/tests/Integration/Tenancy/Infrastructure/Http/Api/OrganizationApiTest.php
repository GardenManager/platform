<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use GardenManager\Identity\Tenancy\Application\Command\CreateOrganizationCommandHandler;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\CreateOrganizationProcessor;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * POST /v1/organizations, with access tokens of the stub provider.
 */
#[CoversClass(CreateOrganizationProcessor::class)]
#[CoversClass(CreateOrganizationCommandHandler::class)]
final class OrganizationApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;
    use SelfSignUp;

    private string $subject = '';

    public function testAPrincipalWithAVerifiedEmailCreatesAnOrganizationThatItAdministers(): void
    {
        $client = self::createClient();
        $token = $this->verified($client);
        $organizations = TenancyRows::organizations();

        $organization = self::call($client, 'POST', '/v1/organizations', $token, ['name' => ' Riverside Allotments ']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['id', 'name', 'personal', 'createdAt'], array_keys($organization));
        self::assertSame(['Riverside Allotments', false], [$organization['name'] ?? null, $organization['personal'] ?? null]);
        self::assertSame($organizations + 1, TenancyRows::organizations());
        self::assertIsString($organization['id'] ?? null);
        self::assertSame(
            [sprintf('organization:%s#admin@user:%s', $organization['id'], self::principalIdOf($this->subject)->toRfc4122())],
            TupleReads::of(self::getContainer(), 'organization:' . $organization['id']),
        );
    }

    public function testWithoutAUserRecordItIsANotFoundProblemAndNothingIsCreated(): void
    {
        $client = self::createClient();
        $organizations = TenancyRows::organizations();

        $problem = self::call($client, 'POST', '/v1/organizations', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'kai@example.com', 'email_verified' => true]), ['name' => 'Riverside Allotments']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame($organizations, TenancyRows::organizations());
    }

    public function testAnInviteOnlyCellRefusesItAndPersistsNothing(): void
    {
        self::selfSignUp(false);
        $client = self::createClient();
        $organizations = TenancyRows::organizations();

        $problem = self::call($client, 'POST', '/v1/organizations', $this->verified($client), ['name' => 'Riverside Allotments']);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('organization-creation-not-allowed', $problem['type'] ?? null);
        self::assertSame($organizations, TenancyRows::organizations());
    }

    public function testAnEmailThatIsNotVerifiedIsRefusedAndPersistsNothing(): void
    {
        $client = self::createClient();
        $organizations = TenancyRows::organizations();

        $problem = self::call($client, 'POST', '/v1/organizations', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['email' => 'gina@example.com']), ['name' => 'Riverside Allotments']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('email-not-verified', $problem['type'] ?? null);
        self::assertSame($organizations, TenancyRows::organizations());
    }

    public function testABlankNameIsAValidationProblem(): void
    {
        $client = self::createClient();

        $problem = self::call($client, 'POST', '/v1/organizations', $this->verified($client), ['name' => '  ']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertSame(['name'], array_column(is_array($problem['violations'] ?? null) ? $problem['violations'] : [], 'propertyPath'));
    }

    public function testTheSameIdempotencyKeyReturnsTheOriginalOrganization(): void
    {
        $client = self::createClient();
        $token = $this->verified($client);
        $organizations = TenancyRows::organizations();

        $first = self::call($client, 'POST', '/v1/organizations', $token, ['name' => 'Riverside Allotments'], [IdempotencyKeys::HEADER => 'create-riverside']);
        $repeated = self::call($client, 'POST', '/v1/organizations', $token, ['name' => 'Riverside Allotments'], [IdempotencyKeys::HEADER => 'create-riverside']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame(IdempotencyKeys::REPLAYED_HEADER, 'true');
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($first, $repeated);
        self::assertSame($organizations + 1, TenancyRows::organizations());
    }

    public function testTheSameIdempotencyKeyWithAnotherNameIsAProblem(): void
    {
        $client = self::createClient();
        $token = $this->verified($client);
        self::call($client, 'POST', '/v1/organizations', $token, ['name' => 'Riverside Allotments'], [IdempotencyKeys::HEADER => 'create-riverside']);
        $organizations = TenancyRows::organizations();

        $problem = self::call($client, 'POST', '/v1/organizations', $token, ['name' => 'Hillside Allotments'], [IdempotencyKeys::HEADER => 'create-riverside']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('idempotency-key-reused', $problem['type'] ?? null);
        self::assertSame($organizations, TenancyRows::organizations());
    }

    public function testARefusedRequestLeavesItsIdempotencyKeyForTheRetry(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $headers = [IdempotencyKeys::HEADER => 'create-riverside'];
        self::startSession($client, StubOidcProvider::accessToken($subject, ['email' => 'hal@example.com']));
        self::call($client, 'POST', '/v1/organizations', StubOidcProvider::accessToken($subject, ['email' => 'hal@example.com']), ['name' => 'Riverside Allotments'], $headers);
        self::assertResponseStatusCodeSame(403);

        self::call($client, 'POST', '/v1/organizations', StubOidcProvider::accessToken($subject, ['email' => 'hal@example.com', 'email_verified' => true]), ['name' => 'Riverside Allotments'], $headers);

        self::assertResponseStatusCodeSame(201);
        self::assertFalse($client->getResponse()->headers->has(IdempotencyKeys::REPLAYED_HEADER));
    }

    /**
     * The access token of a new user with a verified email, whose user record the login hook created.
     */
    private function verified(KernelBrowser $client): string
    {
        $this->subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($this->subject, ['name' => 'Ivy Example', 'email' => 'ivy@example.com', 'email_verified' => true]);
        self::startSession($client, $token);

        return $token;
    }
}

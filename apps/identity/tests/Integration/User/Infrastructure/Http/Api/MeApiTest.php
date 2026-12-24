<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Http\Api;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\User\Infrastructure\Http\Api\MeProvider;
use GardenManager\Identity\User\Infrastructure\Http\Api\MeResource;
use GardenManager\Identity\User\Infrastructure\Http\Api\StartSessionProcessor;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The login hook POST /v1/me/session and GET /v1/me, with access tokens of the stub provider.
 */
#[CoversClass(MeResource::class)]
#[CoversClass(MeProvider::class)]
#[CoversClass(StartSessionProcessor::class)]
final class MeApiTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string SUBJECT = '0b1f6c2e-5d4a-4e3b-8c7d-9a1e2f3b4c5d';
    /** UUIDv5 of SUBJECT in the CELL_NAMESPACE of .env.test, computed with Python's uuid.uuid5(). */
    private const string PRINCIPAL_ID = 'fe217bf0-b015-58f6-9a73-8385a26fd1e8';

    public function testTheFirstLoginHookCreatesOneRecordUnderTheUuidV5OfTheSubject(): void
    {
        $client = self::createClient();
        $token = StubOidcProvider::accessToken(self::SUBJECT, ['name' => 'Alice Example', 'email' => 'alice@example.com']);

        $me = self::call($client, 'POST', '/v1/me/session', $token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $expected = ['principalId' => self::PRINCIPAL_ID, 'displayName' => 'Alice Example', 'email' => 'alice@example.com'];
        self::assertSame($expected, $me);
        self::assertSame(1, $this->records(self::PRINCIPAL_ID));

        self::assertSame($expected, self::call($client, 'GET', '/v1/me', $token));
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheLoginHookIsIdempotent(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['name' => 'Bob Example']);

        $first = self::call($client, 'POST', '/v1/me/session', $token);
        $second = self::call($client, 'POST', '/v1/me/session', $token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $second);
        self::assertIsString($first['principalId'] ?? null);
        self::assertSame(1, $this->records($first['principalId']));
    }

    public function testMeBeforeTheLoginHookIsAUserNotFoundProblem(): void
    {
        $client = self::createClient();

        $problem = self::call($client, 'GET', '/v1/me', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Carol Example']));

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('user-not-found', $problem['type'] ?? null);
        self::assertSame('User not found', $problem['title'] ?? null);
    }

    public function testADisplayNameChangedAtTheProviderShowsAfterTheNextLoginHook(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        self::call($client, 'POST', '/v1/me/session', StubOidcProvider::accessToken($subject, ['name' => 'Dana Example']));
        $renamed = StubOidcProvider::accessToken($subject, ['name' => 'Dana Renamed']);

        self::assertSame('Dana Example', self::call($client, 'GET', '/v1/me', $renamed)['displayName'] ?? null);

        self::assertSame('Dana Renamed', self::call($client, 'POST', '/v1/me/session', $renamed)['displayName'] ?? null);
        self::assertSame('Dana Renamed', self::call($client, 'GET', '/v1/me', $renamed)['displayName'] ?? null);
    }

    public function testTheDisplayNameFallsBackToThePreferredUsername(): void
    {
        $client = self::createClient();

        $me = self::call($client, 'POST', '/v1/me/session', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), [
            'name' => ' ',
            'preferred_username' => 'erin',
        ]));

        self::assertSame('erin', $me['displayName'] ?? null);
    }

    public function testWithoutProfileClaimsTheRecordHasNoDisplayNameAndNoEmail(): void
    {
        $client = self::createClient();

        $me = self::call($client, 'POST', '/v1/me/session', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122()));

        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('displayName', $me);
        self::assertArrayHasKey('email', $me);
        self::assertNull($me['displayName']);
        self::assertNull($me['email']);
    }

    public function testAnOverlongNameIsCutAndAnOverlongEmailLeftOut(): void
    {
        $client = self::createClient();

        $me = self::call($client, 'POST', '/v1/me/session', StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), [
            'name' => str_repeat('é', 300),
            'email' => str_repeat('a', 312) . '@example.com',
        ]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(str_repeat('é', 255), $me['displayName'] ?? null);
        self::assertNull($me['email'] ?? null);
    }

    public function testWithTheUserinfoHandlerTheProviderAnswersForTheToken(): void
    {
        $saved = [$_SERVER['OIDC_ACCESS_TOKEN_HANDLER'] ?? null, $_ENV['OIDC_ACCESS_TOKEN_HANDLER'] ?? null];
        $_SERVER['OIDC_ACCESS_TOKEN_HANDLER'] = $_ENV['OIDC_ACCESS_TOKEN_HANDLER'] = 'oidc_user_info';

        try {
            $client = self::createClient();
            $token = StubOidcProvider::accessToken(Uuid::v4()->toRfc4122(), ['name' => 'Frank Example', 'iss' => 'https://other.test/']);

            $me = self::call($client, 'POST', '/v1/me/session', $token);
        } finally {
            [$_SERVER['OIDC_ACCESS_TOKEN_HANDLER'], $_ENV['OIDC_ACCESS_TOKEN_HANDLER']] = $saved;
        }

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Frank Example', $me['displayName'] ?? null);
    }

    private function records(string $principalId): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $connection = $entityManager->getConnection();
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $count = $transaction->run(static fn(): mixed => $connection->fetchOne('SELECT count(*) FROM app_user WHERE principal_id = ?', [$principalId]));
        self::assertIsInt($count);

        return $count;
    }
}

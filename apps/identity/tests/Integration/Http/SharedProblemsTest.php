<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Api\Testing\OpenApiProblems;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use LogicException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The API answers the problems that the shared packages declare for its operations, as the document describes them.
 */
#[CoversNothing]
final class SharedProblemsTest extends WebTestCase
{
    use ApiRequests;
    use RecordsSpans;

    private const string CONTRACT = __DIR__ . '/../../../../../contracts/openapi/identity.json';
    private const string DOCUMENT = 'https://contracts.gm.test/openapi/identity.json';
    private const string GROUPS = '/v1/tenants/{tenantId}/groups';
    private const string GROUP = self::GROUPS . '/{id}';

    /** The operations whose messages require no permission. */
    private const array WITHOUT_PERMISSION = [
        'GET /v1/me',
        'GET /v1/me/tenants',
        'GET /v1/permissions',
        'GET /v1/tenants/{tenantId}/me/permissions',
        'POST /v1/me/accept-invitation',
        'POST /v1/me/preview-invitation',
        'POST /v1/me/redeem-bootstrap-token',
        'POST /v1/me/session',
        'POST /v1/me/sign-up',
        'POST /v1/organizations',
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testEveryOtherOperationDeclaresThatThePermissionIsDenied(): void
    {
        $without = array_keys(array_filter($this->problems()->all(), static fn(array $problems): bool => !isset($problems['permission-denied'])));
        sort($without);

        self::assertSame(self::WITHOUT_PERMISSION, $without);
    }

    public function testEveryOperationAnswersTheDeclaredProblemWithoutAToken(): void
    {
        foreach (array_keys($this->problems()->all()) as $operation) {
            [$method, $path] = [strstr($operation, ' ', true), strstr($operation, '/')];
            self::assertIsString($method);
            self::assertIsString($path);

            $this->client->request($method, $this->uri($path, new Ulid()), server: ['HTTP_ACCEPT' => 'application/json']);

            $this->assertAnswers('unauthenticated', $operation);
        }
    }

    /**
     * @param array<string, string> $headers as server variables
     */
    #[DataProvider('requests')]
    public function testTheApiAnswersTheProblemOfTheRequest(string $type, string $method, string $path, array $headers = [], string $body = '{"name":"Bakers"}', string $query = ''): void
    {
        $token = $this->token();
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($token));

        $this->request($method, $path, $token, $tenant, $headers, $body, $query);

        $this->assertAnswers($type, $method . ' ' . $path);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: array<string, string>, 4?: string, 5?: string}>
     */
    public static function requests(): iterable
    {
        yield 'another format' => ['not-acceptable', 'GET', self::GROUPS, ['HTTP_ACCEPT' => 'application/xml']];
        yield 'another body format' => ['unsupported-media-type', 'POST', self::GROUPS, ['CONTENT_TYPE' => 'application/xml'], '<name/>'];
        yield 'a malformed body' => ['bad-request', 'POST', self::GROUPS, [], '{'];
        yield 'an invalid field' => ['validation-failed', 'POST', self::GROUPS, [], '{"name":" "}'];
        yield 'an invalid parameter' => ['validation-failed', 'DELETE', self::GROUP, [], '', '?confirm=perhaps'];
        yield 'an unknown cursor' => ['cursor-invalid', 'GET', self::GROUPS, [], '', '?cursor=unknown'];
        yield 'no key' => ['idempotency-key-missing', 'POST', self::GROUPS, ['HTTP_IDEMPOTENCY_KEY' => '']];
        yield 'a malformed key' => ['idempotency-key-invalid', 'POST', self::GROUPS, ['HTTP_IDEMPOTENCY_KEY' => 'a key']];
        yield 'no version' => ['if-match-missing', 'PATCH', self::GROUP, ['HTTP_IF_MATCH' => '']];
    }

    public function testTheApiAnswersTheProblemsOfAUsedKeyAndAnEarlierVersion(): void
    {
        $token = $this->token();
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($token));
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'a-key'];
        $this->request('POST', self::GROUPS, $token, $tenant, $key);
        self::assertResponseStatusCodeSame(201);

        $this->request('POST', self::GROUPS, $token, $tenant, $key);
        self::assertResponseHeaderSame('Idempotency-Replayed', 'true');
        $this->request('POST', self::GROUPS, $token, $tenant, $key, '{"name":"Gardeners"}');
        $this->assertAnswers('idempotency-key-reused', 'POST ' . self::GROUPS);

        $this->request('PATCH', '/v1/tenants/{tenantId}', $token, $tenant, ['HTTP_IF_MATCH' => '"7"']);
        $this->assertAnswers('version-stale', 'PATCH /v1/tenants/{tenantId}');
    }

    public function testTheApiAnswersTheProblemsOfTheTenantAndOfThePermission(): void
    {
        $token = $this->token();
        $principal = AuthorizationTuples::principalOf($token);

        $this->request('GET', self::GROUPS, $token, new Ulid());
        $this->assertAnswers('tenant-access-revoked', 'GET ' . self::GROUPS);

        $unknown = new Ulid();
        AuthorizationTuples::member(self::getContainer(), $unknown, $principal);
        $this->request('GET', self::GROUPS, $token, $unknown);
        $this->assertAnswers('tenant-not-found', 'GET ' . self::GROUPS);

        foreach ([['tenant-provisioning', TenantStatus::Provisioning], ['tenant-suspended', TenantStatus::Suspended], ['tenant-deleting', TenantStatus::Deleting]] as [$type, $status]) {
            $this->request('GET', self::GROUPS, $token, StoredTenants::create(self::getContainer(), $status, $principal));
            $this->assertAnswers($type, 'GET ' . self::GROUPS);
        }

        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf($this->token()));
        StoredTenants::addMember(self::getContainer(), $tenant, $principal);
        $this->request('GET', self::GROUPS, $token, $tenant);
        $this->assertAnswers('permission-denied', 'GET ' . self::GROUPS);
    }

    /**
     * @param array<string, string> $headers as server variables, an empty one for none
     */
    private function request(string $method, string $path, string $token, Ulid $tenant, array $headers = [], string $body = '{"name":"Bakers"}', string $query = ''): void
    {
        $this->client->request($method, $this->uri($path, $tenant) . $query, server: array_filter($headers + [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json',
        ] + ('POST' === $method ? ['HTTP_IDEMPOTENCY_KEY' => Uuid::v4()->toRfc4122()] : []), static fn(string $value): bool => '' !== $value), content: $body);
    }

    private function uri(string $path, Ulid $tenant): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn(array $variable): string => match ($variable[1]) {
            'tenantId' => (string) $tenant,
            'userId' => Uuid::v4()->toRfc4122(),
            default => (string) new Ulid(),
        }, $path);
    }

    private function token(): string
    {
        return StubOidcProvider::accessToken(Uuid::v4()->toRfc4122());
    }

    /**
     * The last answer is the problem, the operation declares it with that status, and it matches its schema.
     */
    private function assertAnswers(string $type, string $operation): void
    {
        $response = $this->client->getResponse();
        $problem = json_decode((string) $response->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($problem, $operation);
        self::assertSame($type, $problem->type ?? null, $operation);
        self::assertSame($this->problems()->all()[$operation][$type] ?? null, $response->getStatusCode(), $operation);

        $validator = new Validator();
        ($validator->resolver() ?? throw new LogicException('Missing schema resolver.'))->registerRaw($this->document(), self::DOCUMENT);
        $name = str_replace('-', '', ucwords($type, '-')) . 'Problem';
        self::assertTrue($validator->validate($problem, self::DOCUMENT . '#/components/schemas/' . $name)->isValid(), $operation . ' ' . $type);
    }

    private function problems(): OpenApiProblems
    {
        $document = json_decode(json_encode($this->document(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return new OpenApiProblems($document);
    }

    private function document(): object
    {
        $document = json_decode((string) file_get_contents(self::CONTRACT), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($document);

        return $document;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\Http;

use DateTimeImmutable;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Audit\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Audit\Tests\Fixture\Http\TestUser;
use LogicException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;

/**
 * The OpenAPI document in contracts/openapi is the one the API exports, it describes the filters and the page of the
 * audit log, and the pages the API answers match the schema it gives them.
 */
#[CoversNothing]
final class OpenApiContractTest extends WebTestCase
{
    use RecordsSpans;

    private const string CONTRACT = __DIR__ . '/../../../../../contracts/openapi/audit.json';
    private const string DOCUMENT = 'https://contracts.gm.test/openapi/audit.json';
    private const string PATH = '/v1/tenants/{tenantId}/audit-entries';

    public function testTheCommittedDocumentIsTheExportedOne(): void
    {
        self::assertSame($this->committed(), $this->exported(), 'contracts/openapi/audit.json differs from the API; run make openapi.');
    }

    public function testTheDocumentDescribesTheFiltersAndThePageOfTheAuditLog(): void
    {
        $operation = $this->member($this->member($this->member($this->committed(), 'paths'), self::PATH), 'get');
        $parameters = array_map(
            static fn(mixed $parameter): array => is_array($parameter) ? array_intersect_key($parameter, ['name' => 0, 'in' => 0, 'required' => 0]) : [],
            $this->member($operation, 'parameters'),
        );
        $page = $this->member($this->member($this->member($this->committed(), 'components'), 'schemas'), 'AuditEntries');

        self::assertSame(['application/json'], array_keys($this->member($this->member($this->member($operation, 'responses'), '200'), 'content')));
        self::assertSame([
            ['name' => 'tenantId', 'in' => 'path', 'required' => true],
            ...array_map(
                static fn(string $name): array => ['name' => $name, 'in' => 'query', 'required' => false],
                ['actor', 'action', 'kind', 'resourceType', 'resourceId', 'from', 'to', 'limit', 'cursor'],
            ),
        ], $parameters);
        self::assertSame(['items', 'next', 'previous'], $this->member($page, 'required'));
        $item = $this->member($this->member($this->member($page, 'properties'), 'items'), 'items');
        self::assertSame(array_column(AuditAction::cases(), 'value'), $this->member($this->member($this->member($item, 'properties'), 'action'), 'enum'));
    }

    public function testThePagesOfTheApiMatchTheSchemaOfTheDocument(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = TestUser::create();
        $tenant = new Ulid();
        TestUser::member(self::getContainer(), $user->principal, $tenant);
        TestUser::allow(self::getContainer(), $user->principal, 'can_view_audit_log', $tenant);
        $month = StoredAuditEntries::month();
        StoredAuditEntries::addAll($tenant, [
            [$month->modify('+1 hour'), ['action' => 'create', 'before' => null, 'after' => ['role' => 'owner', 'userId' => null]]],
            [$month->modify('+2 hours'), ['actor' => 'service:identity', 'on_behalf_of' => StoredAuditEntries::ACTOR]],
            [$month->modify('+3 hours'), ['action' => 'delete', 'resource_type' => 'identity.membership', 'resource_id' => new Ulid(), 'after' => null]],
            [$month->modify('+4 hours'), ['action' => 'sensitive-read', 'resource_type' => 'identity.user', 'resource_id' => null, 'before' => null, 'after' => ['route' => 'members', 'count' => 0, 'ids' => []]]],
        ]);

        $first = $this->page($client, $user, $tenant, 'limit=2');
        $next = $first->next ?? null;
        self::assertIsString($next);
        $second = $this->page($client, $user, $tenant, 'limit=2&cursor=' . $next);
        $empty = $this->page($client, $user, $tenant, 'to=' . urlencode(new DateTimeImmutable('2001-01-01T00:00:00Z')->format(DATE_RFC3339)));

        foreach (['first page' => $first, 'second page' => $second, 'empty page' => $empty] as $name => $answer) {
            $result = $this->validator()->validate($answer, self::DOCUMENT . '#/components/schemas/AuditEntries');
            $error = $result->error();
            self::assertNull($error, $name . ': ' . (null === $error ? '' : json_encode(new ErrorFormatter()->format($error), JSON_THROW_ON_ERROR)));
        }
        self::assertIsString($first->next ?? null);
        self::assertIsString($second->previous ?? null);
        self::assertSame([], $empty->items ?? null);
    }

    private function validator(): Validator
    {
        $validator = new Validator();
        $resolver = $validator->resolver() ?? throw new LogicException('Missing schema resolver.');
        $document = json_decode((string) file_get_contents(self::CONTRACT), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($document);
        $resolver->registerRaw($document, self::DOCUMENT);

        return $validator;
    }

    /**
     * The answer as JSON values, objects as objects, as a schema validates them.
     */
    private function page(KernelBrowser $client, TestUser $user, Ulid $tenant, string $query): stdClass
    {
        $client->request('GET', sprintf('/v1/tenants/%s/audit-entries?%s', $tenant, $query), server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $user->accessToken,
        ]);
        self::assertResponseIsSuccessful();
        $page = json_decode((string) $client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $page);

        return $page;
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @return array<array-key, mixed>
     */
    private function member(array $object, string $name): array
    {
        $member = $object[$name] ?? null;
        self::assertIsArray($member, sprintf('The document has no "%s" here.', $name));

        return $member;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function committed(): array
    {
        self::assertFileExists(self::CONTRACT, 'contracts/openapi/audit.json is missing; run make openapi.');
        $document = json_decode((string) file_get_contents(self::CONTRACT), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function exported(): array
    {
        $command = new CommandTester(new Application(self::bootKernel())->find('api:openapi:export'));
        self::assertSame(0, $command->execute([]));
        $document = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }
}

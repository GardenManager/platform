<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Http\Api;

use GardenManager\Skeleton\Example\Infrastructure\Http\Api\CreateExampleProcessor;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleProvider;
use GardenManager\Skeleton\Example\Infrastructure\Http\Api\ExampleResource;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(CreateExampleProcessor::class)]
#[CoversClass(ExampleProvider::class)]
#[CoversClass(ExampleResource::class)]
final class ExampleApiTest extends WebTestCase
{
    public function testCreatesAnExampleAndReadsItBack(): void
    {
        $client = self::createClient();
        $tenantId = (string) new Ulid();

        $created = $this->post($client, '/v1/tenants/' . $tenantId . '/examples', '{"name": "Rose bed"}');

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($tenantId, $created['tenantId'] ?? null);
        self::assertSame('Rose bed', $created['name'] ?? null);
        self::assertIsString($created['id'] ?? null);
        self::assertTrue(Ulid::isValid($created['id'], Ulid::FORMAT_BASE_32));

        $client->request('GET', '/v1/tenants/' . $tenantId . '/examples/' . $created['id']);

        self::assertResponseIsSuccessful();
        self::assertSame($created, $this->json($client));
    }

    public function testAnExampleOfAnotherTenantIsAProblem(): void
    {
        $client = self::createClient();
        $created = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": "Rose bed"}');
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/v1/tenants/' . new Ulid() . '/examples/' . $created['id']);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('example-not-found', $this->json($client)['type'] ?? null);
    }

    public function testABlankNameFailsValidation(): void
    {
        $client = self::createClient();

        $problem = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": ""}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation-failed', $problem['type'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(['name'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $client = self::createClient();

        $problem = $this->post($client, '/v1/tenants/' . new Ulid() . '/examples', '{"name": ');

        self::assertResponseStatusCodeSame(400);
        self::assertSame('bad-request', $problem['type'] ?? null);
    }

    public function testATenantThatIsNotAUlidMatchesNoRoute(): void
    {
        $client = self::createClient();

        $client->request('GET', '/v1/tenants/42/examples/' . new Ulid());

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not-found', $this->json($client)['type'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function post(KernelBrowser $client, string $uri, string $body): array
    {
        $client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body);

        return $this->json($client);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}

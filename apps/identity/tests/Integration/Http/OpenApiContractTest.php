<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The OpenAPI document in contracts/openapi is the one the API exports, and it describes the endpoints of the
 * organizations and tenants.
 */
#[CoversNothing]
final class OpenApiContractTest extends KernelTestCase
{
    private const string CONTRACT = __DIR__ . '/../../../../../contracts/openapi/identity.json';

    public function testTheCommittedDocumentIsTheExportedOne(): void
    {
        self::assertSame($this->committed(), $this->exported(), 'contracts/openapi/identity.json differs from the API; run make openapi.');
    }

    public function testTheDocumentDescribesTheEndpointsOfOrganizationsAndTenants(): void
    {
        foreach (['/v1/organizations', '/v1/organizations/{organizationId}/tenants'] as $path) {
            $operation = $this->post($path);
            self::assertArrayHasKey('201', $this->member($operation, 'responses'), sprintf('POST %s', $path));
            $headers = [];
            foreach ($this->member($operation, 'parameters') as $parameter) {
                if (is_array($parameter) && 'header' === ($parameter['in'] ?? null)) {
                    $headers[] = $parameter['name'] ?? null;
                }
            }
            self::assertSame([IdempotencyKeys::HEADER], $headers, sprintf('POST %s takes an idempotency key', $path));
        }
        self::assertArrayHasKey('200', $this->member($this->post('/v1/me/sign-up'), 'responses'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function post(string $path): array
    {
        return $this->member($this->member($this->member($this->committed(), 'paths'), $path), 'post');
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
        self::assertFileExists(self::CONTRACT, 'contracts/openapi/identity.json is missing; run make openapi.');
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

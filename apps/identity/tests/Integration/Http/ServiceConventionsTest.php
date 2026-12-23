<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[CoversClass(Kernel::class)]
final class ServiceConventionsTest extends WebTestCase
{
    public function testAnUnknownRouteUnderTheVersionPrefixIsAProblem(): void
    {
        $client = self::createClient();

        $client->request('GET', '/v1/nothing-here');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(['type' => 'not-found', 'title' => 'Not Found', 'status' => 404], array_intersect_key(
            $this->json($client),
            ['type' => true, 'title' => true, 'status' => true],
        ));
    }

    public function testLivenessAndReadinessAnswerOutsideTheVersionPrefixWithoutAToken(): void
    {
        $client = self::createClient();

        $client->request('GET', '/health/live');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/health/ready');
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'pass', 'checks' => ['group_claim' => 'pass', 'database' => 'pass', 'redis' => 'pass']], $this->json($client));
    }

    public function testTheForwardedPrefixOfTheProxyIsTrusted(): void
    {
        $client = self::createClient();

        $client->request('GET', '/health/live', server: ['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_PREFIX' => '/identity']);

        self::assertSame('/identity', $client->getRequest()->getBaseUrl());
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

<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Web\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[CoversClass(Kernel::class)]
final class WebConventionsTest extends WebTestCase
{
    public function testLivenessAndReadinessAnswerWithoutLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', 'https://app.gm.localtest.me/health/live');
        self::assertResponseIsSuccessful();

        $client->request('GET', 'https://app.gm.localtest.me/health/ready');
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'pass', 'checks' => ['redis' => 'pass']], $this->json($client));
        self::assertSame([], $client->getCookieJar()->all());
    }

    public function testTheForwardedProtocolOfTheProxyIsTrusted(): void
    {
        $client = self::createClient();

        $client->request('GET', 'http://app.gm.localtest.me/health/live', server: ['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        self::assertTrue($client->getRequest()->isSecure());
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

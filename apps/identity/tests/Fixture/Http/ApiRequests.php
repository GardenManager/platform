<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Requests to the API of a kernel browser, with a bearer access token when one is given, and their JSON answers.
 */
trait ApiRequests
{
    /**
     * @return array<array-key, mixed>
     */
    private static function call(KernelBrowser $client, string $method, string $uri, ?string $accessToken = null): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        }
        $client->request($method, $uri, server: $server);

        return self::body($client);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function body(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($body);

        return $body;
    }
}

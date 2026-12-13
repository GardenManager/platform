<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Requests to the API of a kernel browser, with a bearer access token when one is given, a JSON body and headers, and
 * their JSON answers.
 */
trait ApiRequests
{
    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     *
     * @return array<array-key, mixed>
     */
    private static function call(KernelBrowser $client, string $method, string $uri, ?string $accessToken = null, ?array $json = null, array $headers = []): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        }
        if (null !== $json) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $client->request($method, $uri, server: $server, content: null === $json ? null : json_encode($json, JSON_THROW_ON_ERROR));

        return self::body($client);
    }

    /**
     * Calls the login hook, which creates the user record of the principal that owning a tenant needs.
     */
    private static function startSession(KernelBrowser $client, string $accessToken): void
    {
        self::call($client, 'POST', '/v1/me/session', $accessToken);
        Assert::assertSame(200, $client->getResponse()->getStatusCode());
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

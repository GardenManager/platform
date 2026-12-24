<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Http;

use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

/**
 * Requests to the API of a kernel browser, with a bearer access token when one is given, a JSON body and headers, and
 * their JSON answers.
 */
trait ApiRequests
{
    /**
     * A POST gets an idempotency key of its own unless the headers name one; null sends none.
     *
     * @param array<string, string|null> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function call(KernelBrowser $client, string $method, string $uri, ?string $accessToken = null, ?string $json = null, array $headers = []): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        }
        if (null !== $json) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        foreach ($headers + ('POST' === $method ? [IdempotencyKeys::HEADER => Uuid::v4()->toRfc4122()] : []) as $name => $value) {
            if (null !== $value) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }
        $client->request($method, $uri, server: $server, content: $json);

        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($body);

        return $body;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use GardenManager\Identity\Tests\Fixture\Tenancy\Provisioning;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Ulid;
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
     * @param array<string, mixed>|null  $json
     * @param array<string, string|null> $headers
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
        foreach ($headers + ('POST' === $method ? [IdempotencyKeys::HEADER => Uuid::v4()->toRfc4122()] : []) as $name => $value) {
            if (null !== $value) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }
        $client->request($method, $uri, server: $server, content: null === $json ? null : json_encode($json, JSON_THROW_ON_ERROR));

        return self::body($client);
    }

    /**
     * A PATCH of the fields as a JSON merge patch, with the ETag as its If-Match; null sends none.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<array-key, mixed>
     */
    private static function patch(KernelBrowser $client, string $uri, string $accessToken, array $fields, ?string $etag = '"1"'): array
    {
        $client->request('PATCH', $uri, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ] + (null === $etag ? [] : ['HTTP_IF_MATCH' => $etag]), content: json_encode((object) $fields, JSON_THROW_ON_ERROR));

        return self::body($client);
    }

    /**
     * POST /v1/organizations, which makes the principal of the token the admin of the new organization.
     *
     * @param array<string, mixed>       $json
     * @param array<string, string|null> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function createOrganization(KernelBrowser $client, string $accessToken, array $json = ['name' => 'Riverside Allotments'], array $headers = []): array
    {
        return self::call($client, 'POST', '/v1/organizations', $accessToken, $json, $headers);
    }

    /**
     * POST /v1/organizations/{organizationId}/tenants, and the provisioning of the new tenant, which makes the principal of
     * the token its owner.
     *
     * @param array<string, mixed>       $json
     * @param array<string, string|null> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function createTenant(KernelBrowser $client, string $accessToken, string $organizationId, array $json = ['name' => 'North plots'], array $headers = []): array
    {
        $tenant = self::call($client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $accessToken, $json, $headers);
        Assert::assertSame(201, $client->getResponse()->getStatusCode());
        Assert::assertIsString($tenant['id'] ?? null);
        Provisioning::complete(static::getContainer(), Ulid::fromString($tenant['id']));

        return $tenant;
    }

    /**
     * POST /v1/me/sign-up, and the provisioning of the new tenant of the personal organization, unless the principal had
     * one.
     *
     * @return array<array-key, mixed> the personal organization
     */
    private static function signUp(KernelBrowser $client, string $accessToken): array
    {
        $organization = self::call($client, 'POST', '/v1/me/sign-up', $accessToken);
        Assert::assertSame(200, $client->getResponse()->getStatusCode());
        Assert::assertIsString($organization['id'] ?? null);
        $tenants = TenancyRows::tenantsOf(Ulid::fromString($organization['id'])->toRfc4122());
        Assert::assertCount(1, $tenants);
        if ('provisioning' === $tenants[0]['status']) {
            Provisioning::complete(static::getContainer(), Ulid::fromString($tenants[0]['tenant_id']));
        }

        return $organization;
    }

    /**
     * The checks that the checker of the current container sent to OpenFGA, each with its consistency: those of the last
     * request, or of every request of a kernel browser that does not reboot.
     *
     * @return list<array{check: string, consistency: mixed}> such as `tenant:<id>#can_view_tenant@user:<id>`
     */
    private static function openFgaChecks(): array
    {
        $http = static::getContainer()->get(RecordingHttpClient::class);
        Assert::assertInstanceOf(RecordingHttpClient::class, $http);
        $checks = [];
        foreach ($http->requests as $request) {
            $body = $request['json'];
            if (str_ends_with($request['url'], '/check') && is_array($body) && is_array($body['tuple_key'] ?? null)) {
                $tuple = $body['tuple_key'];
                $checks[] = [
                    'check' => sprintf('%s#%s@%s', is_string($tuple['object'] ?? null) ? $tuple['object'] : '', is_string($tuple['relation'] ?? null) ? $tuple['relation'] : '', is_string($tuple['user'] ?? null) ? $tuple['user'] : ''),
                    'consistency' => $body['consistency'] ?? null,
                ];
            }
        }

        return $checks;
    }

    /**
     * The BatchChecks that the checker of the current container sent to OpenFGA, each with its checks and consistency:
     * those of the last request, or of every request of a kernel browser that does not reboot.
     *
     * @return list<array{checks: list<string>, consistency: mixed}> checks such as `tenant:<id>#can_manage_tenant@user:<id>`
     */
    private static function openFgaBatchChecks(): array
    {
        $http = static::getContainer()->get(RecordingHttpClient::class);
        Assert::assertInstanceOf(RecordingHttpClient::class, $http);
        $batches = [];
        foreach ($http->requests as $request) {
            $body = $request['json'];
            if (str_ends_with($request['url'], '/batch-check') && is_array($body) && is_array($body['checks'] ?? null)) {
                $checks = [];
                foreach ($body['checks'] as $check) {
                    $tuple = is_array($check) && is_array($check['tuple_key'] ?? null) ? $check['tuple_key'] : [];
                    $checks[] = sprintf('%s#%s@%s', is_string($tuple['object'] ?? null) ? $tuple['object'] : '', is_string($tuple['relation'] ?? null) ? $tuple['relation'] : '', is_string($tuple['user'] ?? null) ? $tuple['user'] : '');
                }
                $batches[] = ['checks' => $checks, 'consistency' => $body['consistency'] ?? null];
            }
        }

        return $batches;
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
     * @return array<array-key, mixed> the JSON of the answer, or nothing for an answer without a body
     */
    private static function body(KernelBrowser $client): array
    {
        $content = (string) $client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($body);

        return $body;
    }
}

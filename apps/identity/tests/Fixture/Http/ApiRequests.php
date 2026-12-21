<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Ulid;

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
     * POST /v1/organizations, and the tuple of OpenFGA that makes the principal of the token an admin of the new
     * organization, as the projection of the facts of identity will.
     *
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function createOrganization(KernelBrowser $client, string $accessToken, array $json = ['name' => 'Riverside Allotments'], array $headers = []): array
    {
        $organization = self::call($client, 'POST', '/v1/organizations', $accessToken, $json, $headers);
        if (is_string($organization['id'] ?? null)) {
            AuthorizationTuples::organizationAdmin(static::getContainer(), Ulid::fromString($organization['id']), AuthorizationTuples::principalOf($accessToken));
        }

        return $organization;
    }

    /**
     * POST /v1/organizations/{organizationId}/tenants, and the tuples of OpenFGA of the new tenant: its organization and
     * the principal of the token as its owner, as the projection of the facts of identity will.
     *
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     *
     * @return array<array-key, mixed>
     */
    private static function createTenant(KernelBrowser $client, string $accessToken, string $organizationId, array $json = ['name' => 'North plots'], array $headers = []): array
    {
        $tenant = self::call($client, 'POST', sprintf('/v1/organizations/%s/tenants', $organizationId), $accessToken, $json, $headers);
        if (is_string($tenant['id'] ?? null)) {
            AuthorizationTuples::tenantOf(static::getContainer(), Ulid::fromString($tenant['id']), Ulid::fromString($organizationId));
            AuthorizationTuples::owner(static::getContainer(), Ulid::fromString($tenant['id']), AuthorizationTuples::principalOf($accessToken));
        }

        return $tenant;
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

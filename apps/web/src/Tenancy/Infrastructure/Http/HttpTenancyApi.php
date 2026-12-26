<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use GardenManager\Web\Tenancy\Application\View\MyTenants;
use GardenManager\Web\Tenancy\Application\View\TenantDetails;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the organizations and tenants of identity through its scoped client, which carries the access token of the
 * session and the trace context. The first page of the user's tenants is read once per request, until a call of
 * this client changes them.
 */
final class HttpTenancyApi implements TenancyApi, ResetInterface
{
    private const string MY_TENANTS = 'v1/me/tenants';

    private readonly ApiClient $api;
    private ?MyTenants $firstPage = null;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    public function myTenants(?string $cursor = null): MyTenants
    {
        if (null === $cursor && null !== $this->firstPage) {
            return $this->firstPage;
        }
        $page = $this->api->page(self::MY_TENANTS, null === $cursor ? [] : ['query' => ['cursor' => $cursor]]);
        $tenants = new MyTenants(array_map(self::myTenant(...), $page->items), $page->next, $page->previous);

        return null === $cursor ? $this->firstPage = $tenants : $tenants;
    }

    public function myPermissions(Ulid $tenantId): array
    {
        $path = sprintf('v1/tenants/%s/me/permissions', $tenantId);
        $answer = $this->api->request('GET', $path)['permissions'] ?? null;
        $permissions = [];
        foreach (is_array($answer) && array_is_list($answer) ? $answer : [null] as $permission) {
            $permissions[] = is_string($permission) ? $permission : throw ApiTransportFailed::unexpectedResponse('GET', $path, 200, 'without a list of permissions');
        }

        return $permissions;
    }

    public function enterTenant(Ulid $tenantId): void
    {
        $this->api->request('POST', sprintf('v1/tenants/%s/me/session', $tenantId));
    }

    public function signUp(): void
    {
        $this->firstPage = null;
        $this->api->request('POST', 'v1/me/sign-up');
    }

    public function createOrganization(string $name, string $idempotencyKey): Ulid
    {
        return self::id('POST', 'v1/organizations', $this->api->create('v1/organizations', $idempotencyKey, ['name' => $name]));
    }

    public function createTenant(Ulid $organizationId, string $name, string $idempotencyKey): Ulid
    {
        $this->firstPage = null;
        $path = sprintf('v1/organizations/%s/tenants', $organizationId);

        return self::id('POST', $path, $this->api->create($path, $idempotencyKey, ['name' => $name]));
    }

    public function tenant(Ulid $tenantId): TenantDetails
    {
        $path = sprintf('v1/tenants/%s', $tenantId);
        $tenant = $this->api->item($path);
        $name = $tenant->members['name'] ?? null;
        $organizationId = $tenant->members['organizationId'] ?? null;
        if (!is_string($name) || !is_string($organizationId) || !Ulid::isValid($organizationId, Ulid::FORMAT_BASE_32)) {
            throw ApiTransportFailed::unexpectedResponse('GET', $path, 200, 'with a tenant without a name or an organization');
        }

        return new TenantDetails($name, $tenant->etag, Ulid::fromString($organizationId));
    }

    public function renameTenant(Ulid $tenantId, string $etag, string $name): void
    {
        $this->firstPage = null;
        $this->api->change(sprintf('v1/tenants/%s', $tenantId), $etag, ['name' => $name]);
    }

    public function leaveTenant(Ulid $tenantId): void
    {
        $this->firstPage = null;
        $this->api->request('DELETE', self::MY_TENANTS . '/' . $tenantId);
    }

    public function deleteTenant(Ulid $organizationId, Ulid $tenantId, string $name): void
    {
        $this->firstPage = null;
        $this->api->request('PUT', sprintf('v1/organizations/%s/tenants/%s/deletion', $organizationId, $tenantId), ['json' => ['name' => $name]]);
    }

    public function reset(): void
    {
        $this->firstPage = null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function myTenant(array $item): MyTenant
    {
        $id = $item['id'] ?? null;
        $name = $item['name'] ?? null;
        $status = $item['status'] ?? null;
        $access = $item['access'] ?? null;
        if (!is_string($id) || !Ulid::isValid($id, Ulid::FORMAT_BASE_32) || !is_string($name) || !is_string($status) || !is_string($access)) {
            throw ApiTransportFailed::unexpectedResponse('GET', self::MY_TENANTS, 200, 'with a tenant that is not {id, name, status, access}');
        }

        return new MyTenant(Ulid::fromString($id), $name, $status, $access);
    }

    /**
     * @param array<string, mixed> $created
     */
    private static function id(string $method, string $path, array $created): Ulid
    {
        $id = $created['id'] ?? null;

        return is_string($id) && Ulid::isValid($id, Ulid::FORMAT_BASE_32)
            ? Ulid::fromString($id)
            : throw ApiTransportFailed::unexpectedResponse($method, $path, 201, 'without the id of what it created');
    }
}

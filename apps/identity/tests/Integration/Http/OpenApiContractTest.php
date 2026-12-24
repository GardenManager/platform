<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Http;

use GardenManager\Identity\Tenancy\Application\TenantPermissionCatalog;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantAccess;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Api\Concurrency\ConditionalRequests;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The OpenAPI document in contracts/openapi is the one the API exports, and it describes the endpoints of the
 * organizations and tenants and the tenants of the principal.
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

    public function testEveryPostDocumentsItsKeyAndEveryPatchItsVersion(): void
    {
        $exempt = ['/v1/me/session', '/v1/tenants/{tenantId}/me/session', '/v1/me/sign-up', '/v1/me/redeem-bootstrap-token', '/v1/me/preview-invitation', '/v1/me/accept-invitation'];
        $keyed = 0;
        foreach ($this->member($this->committed(), 'paths') as $path => $item) {
            self::assertIsArray($item);
            foreach (['post' => IdempotencyKeys::HEADER, 'patch' => ConditionalRequests::HEADER] as $method => $header) {
                if (!isset($item[$method])) {
                    continue;
                }
                $operation = $this->member($item, $method);
                $parameters = array_filter(is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [], static fn(mixed $parameter): bool => is_array($parameter) && 'header' === ($parameter['in'] ?? null));
                self::assertSame(in_array($path, $exempt, true) ? [] : [[$header, true]], array_map(static fn(array $parameter): array => [$parameter['name'] ?? null, $parameter['required'] ?? null], array_values($parameters)), sprintf('%s %s', $method, $path));
                ++$keyed;
            }
            if (isset($item['patch'])) {
                foreach (['get', 'patch'] as $method) {
                    self::assertSame(['ETag'], array_keys($this->member($this->member($this->member($this->member($item, $method), 'responses'), '200'), 'headers')), sprintf('%s %s', $method, $path));
                }
            }
        }
        self::assertSame(17, $keyed);
        self::assertSame(['Idempotency-Replayed', 'ETag'], array_keys($this->member($this->member($this->member($this->post('/v1/tenants/{tenantId}/groups'), 'responses'), '201'), 'headers')));
    }

    public function testBootstrapAcceptsAWriteOnlyTokenAndReturnsNoContent(): void
    {
        $operation = $this->post('/v1/me/redeem-bootstrap-token');
        $responses = $this->member($operation, 'responses');
        self::assertArrayHasKey('204', $responses);
        self::assertArrayHasKey('503', $responses);
        self::assertSame(['$ref' => '#/components/responses/TooManyRequestsProblem'], $responses['429'] ?? null);
        self::assertArrayHasKey('Retry-After', $this->member($this->member($this->member($this->member($this->committed(), 'components'), 'responses'), 'TooManyRequestsProblem'), 'headers'));
        $schema = $this->member($this->member($this->member($this->committed(), 'components'), 'schemas'), 'Bootstrap');
        self::assertSame(['token'], $schema['required'] ?? null);
        self::assertTrue($this->member($this->member($schema, 'properties'), 'token')['writeOnly'] ?? null);
    }

    public function testTheDocumentDescribesThePageOfTheTenantsOfThePrincipal(): void
    {
        $operation = $this->member($this->member($this->member($this->committed(), 'paths'), '/v1/me/tenants'), 'get');
        $page = $this->member($this->member($this->member($this->committed(), 'components'), 'schemas'), 'MyTenants');
        $properties = $this->member($page, 'properties');
        $item = $this->member($this->member($properties, 'items'), 'items');

        self::assertSame(['application/json'], array_keys($this->member($this->member($this->member($operation, 'responses'), '200'), 'content')));
        self::assertSame([['name' => 'cursor', 'in' => 'query', 'required' => false]], array_map(
            static fn(mixed $parameter): array => is_array($parameter) ? array_intersect_key($parameter, ['name' => 0, 'in' => 0, 'required' => 0]) : [],
            $this->member($operation, 'parameters'),
        ));
        self::assertSame(['items', 'next', 'previous'], array_keys($properties));
        self::assertSame(['id', 'name', 'status', 'access'], $this->member($item, 'required'));
        self::assertSame(array_column(TenantStatus::cases(), 'value'), $this->member($this->member($this->member($item, 'properties'), 'status'), 'enum'));
        self::assertSame(array_column(TenantAccess::cases(), 'value'), $this->member($this->member($this->member($item, 'properties'), 'access'), 'enum'));
    }

    public function testTheDocumentDescribesThePermissionsOfThePrincipalInATenant(): void
    {
        $operation = $this->member($this->member($this->member($this->committed(), 'paths'), '/v1/tenants/{tenantId}/me/permissions'), 'get');
        $answer = $this->member($this->member($this->member($this->committed(), 'components'), 'schemas'), 'MyPermissions');
        $permissions = $this->member($this->member($answer, 'properties'), 'permissions');

        self::assertSame(['application/json'], array_keys($this->member($this->member($this->member($operation, 'responses'), '200'), 'content')));
        self::assertSame([['name' => 'tenantId', 'in' => 'path', 'required' => true]], array_map(
            static fn(mixed $parameter): array => is_array($parameter) ? array_intersect_key($parameter, ['name' => 0, 'in' => 0, 'required' => 0]) : [],
            $this->member($operation, 'parameters'),
        ));
        self::assertSame(['permissions'], $this->member($answer, 'required'));
        self::assertSame('array', $permissions['type'] ?? null);
        self::assertSame(TenantPermissionCatalog::PERMISSIONS, $this->member($this->member($permissions, 'items'), 'enum'));
    }

    public function testTheDocumentDescribesTheRolesWithTheirCatalogAndTheConfirmationOfADeletion(): void
    {
        $paths = $this->member($this->committed(), 'paths');
        $schemas = $this->member($this->member($this->committed(), 'components'), 'schemas');
        $role = $this->member($this->member($schemas, 'Role'), 'properties');
        $body = fn(array $operation, string $type): array => $this->member($this->member($this->member($this->member($operation, 'requestBody'), 'content'), $type), 'schema');
        $item = $this->member($paths, '/v1/tenants/{tenantId}/roles/{id}');
        $catalog = $this->member($this->member($this->member($this->member($schemas, 'RolePermissions'), 'properties'), 'permissions'), 'items');

        self::assertSame([...array_column(DefaultRole::cases(), 'value'), null], $this->member($this->member($role, 'defaultRole'), 'enum'));
        self::assertSame(array_keys($role), $this->member($this->member($this->member($this->member($this->member($schemas, 'Roles'), 'properties'), 'items'), 'items'), 'required'));
        foreach ([
            $role,
            $this->member($body($this->post('/v1/tenants/{tenantId}/roles'), 'application/json'), 'properties'),
            $this->member($body($this->member($item, 'patch'), 'application/merge-patch+json'), 'properties'),
        ] as $properties) {
            self::assertSame(RolePermission::values(), $this->member($this->member($this->member($properties, 'permissions'), 'items'), 'enum'));
        }
        $patch = $this->member($body($this->member($item, 'patch'), 'application/merge-patch+json'), 'properties');
        self::assertSame([['string', 'null'], ['array', 'null']], [$this->member($patch, 'name')['type'] ?? null, $this->member($patch, 'permissions')['type'] ?? null], 'A field that is null stays.');
        self::assertSame(RolePermission::values(), $this->member($this->member($this->member($catalog, 'properties'), 'permission'), 'enum'));
        $delete = $this->member($item, 'delete');
        self::assertSame(['tenantId', 'id', 'confirm'], array_column($this->member($delete, 'parameters'), 'name'));
        self::assertArrayHasKey('409', $this->member($delete, 'responses'));
    }

    public function testTheDocumentDescribesTheGroupsTheirMembersAndTheMembersOfTheTenant(): void
    {
        $paths = $this->member($this->committed(), 'paths');
        $schemas = $this->member($this->member($this->committed(), 'components'), 'schemas');
        $item = fn(string $schema): array => $this->member($this->member($this->member($this->member($schemas, $schema), 'properties'), 'items'), 'items');
        $group = $this->member($paths, '/v1/tenants/{tenantId}/groups/{id}');
        $member = $this->member($paths, '/v1/tenants/{tenantId}/groups/{groupId}/members/{userId}');

        self::assertSame(array_keys($this->member($this->member($schemas, 'Group'), 'properties')), $item('Groups')['required'] ?? null);
        self::assertSame(['userId', 'displayName', 'email', 'origin'], $item('GroupMembers')['required'] ?? null);
        self::assertSame(['userId', 'displayName', 'email', 'role'], $item('Members')['required'] ?? null);
        self::assertSame(['tenantId', 'id', 'confirm'], array_column($this->member($this->member($group, 'delete'), 'parameters'), 'name'));
        self::assertSame(['tenantId', 'cursor', 'notInGroup', 'withoutRole', 'search'], array_column($this->member($this->member($this->member($paths, '/v1/tenants/{tenantId}/members'), 'get'), 'parameters'), 'name'));
        foreach (['put' => '409', 'delete' => '404'] as $method => $status) {
            $responses = $this->member($this->member($member, $method), 'responses');
            self::assertArrayHasKey('204', $responses);
            self::assertArrayHasKey($status, $responses);
        }
    }

    public function testTheDocumentDescribesTheAssignmentsOfTheRolesAndTheAccessOfAMember(): void
    {
        $paths = $this->member($this->committed(), 'paths');
        $schemas = $this->member($this->member($this->committed(), 'components'), 'schemas');
        $parameters = fn(string $path): array => array_column($this->member($this->member($this->member($paths, $path), 'get'), 'parameters'), 'name');
        $properties = fn(string $schema): array => $this->member($this->member($schemas, $schema), 'properties');

        self::assertSame(['tenantId', 'cursor', 'unassignedToMember', 'unassignedToGroup'], $parameters('/v1/tenants/{tenantId}/roles'));
        self::assertSame(['tenantId', 'cursor', 'withoutRole'], $parameters('/v1/tenants/{tenantId}/groups'));
        self::assertSame(['tenantId', 'roleId', 'cursor'], $parameters('/v1/tenants/{tenantId}/roles/{roleId}/assignees'));
        foreach (['members/{userId}', 'groups/{groupId}'] as $assignee) {
            $assignment = $this->member($paths, '/v1/tenants/{tenantId}/roles/{roleId}/' . $assignee);
            foreach (['put' => ['204', '404', '409'], 'delete' => ['204', '404']] as $method => $statuses) {
                self::assertSame([], array_diff($statuses, array_map(strval(...), array_keys($this->member($this->member($assignment, $method), 'responses')))));
            }
        }
        self::assertSame(['items', 'memberCount', 'groupCount', 'next', 'previous'], array_keys($properties('RoleAssignees')));
        self::assertSame(['userId', 'displayName', 'email', 'role', 'groups', 'roles', 'permissions'], array_keys($properties('Member')));
        $removal = $this->member($this->member($paths, '/v1/tenants/{tenantId}/members/{userId}'), 'delete');
        self::assertSame([], array_diff(['204', '403', '404', '409'], array_map(strval(...), array_keys($this->member($removal, 'responses')))));
        $permission = $this->member($this->member($this->member($properties('Member'), 'permissions'), 'items'), 'properties');
        self::assertSame(TenantPermissionCatalog::PERMISSIONS, $this->member($permission, 'permission')['enum'] ?? null);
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

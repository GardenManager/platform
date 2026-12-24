<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\ChangeRoleInput;
use GardenManager\Identity\Tenancy\Application\Dto\CreateRoleInput;
use GardenManager\Identity\Tenancy\Application\View\RoleView;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleLocked;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Concurrency\Versioned;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A role of the tenant of the URL: a default role, which $defaultRole names and nothing changes or deletes, or one the
 * tenant named itself.
 */
#[ApiResource(
    shortName: 'Role',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/roles/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'A role of the tenant with the permissions it holds.',
            provider: RoleProvider::class,
            extraProperties: ['problems' => [RoleNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.role', id: 'id')],
            name: 'role',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/roles',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Creates a role of the tenant.',
            openapi: new Operation(
                summary: 'Create a role of the tenant.',
                description: 'The role is assigned to nobody. Its name is one that no other role of the tenant has, and its permissions are those of GET /v1/permissions.',
                requestBody: new RequestBody('The new role.', new ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['name' => RolesResource::NAME, 'permissions' => RolesResource::PERMISSIONS],
                    'required' => ['name'],
                ]]]), true),
            ),
            input: CreateRoleInput::class,
            read: false,
            processor: CreateRoleProcessor::class,
            extraProperties: ['problems' => [RoleNameTaken::class], 'audit' => AuditClassification::Write],
            name: 'create_role',
        ),
        new Patch(
            uriTemplate: '/tenants/{tenantId}/roles/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Changes the name or the permissions of a role of the tenant.',
            openapi: new Operation(
                summary: 'Change the name or the permissions of a role.',
                description: 'A field that is missing or null stays; permissions are all those the role holds from now on. A permission that the role loses is lost by its assignees within 10 seconds.',
                requestBody: new RequestBody('What changes of the role.', new ArrayObject(['application/merge-patch+json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => ['string', 'null']] + RolesResource::NAME,
                        'permissions' => ['type' => ['array', 'null']] + RolesResource::PERMISSIONS,
                    ],
                ]]]), true),
            ),
            input: ChangeRoleInput::class,
            read: false,
            processor: ChangeRoleProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, RoleLocked::class, RoleNameTaken::class], 'audit' => AuditClassification::Write],
            name: 'change_role',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/roles/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Deletes a role of the tenant and its assignments.',
            parameters: ['confirm' => new QueryParameter(
                schema: ['type' => 'boolean', 'default' => false],
                description: 'Deletes the role also when it is assigned to users or groups, who lose its permissions; without it such a request is a 409 role-in-use problem.',
                required: false,
                constraints: [new Assert\Choice(choices: [DeleteRoleProcessor::CONFIRMED, 'false', false])],
            )],
            openapi: new Operation(
                summary: 'Delete a role and its assignments.',
                description: 'The users and groups that the role is assigned to lose its permissions within 10 seconds. A role that is assigned to someone is deleted only with confirm=true.',
            ),
            output: false,
            read: false,
            processor: DeleteRoleProcessor::class,
            extraProperties: ['problems' => [RoleNotFound::class, RoleLocked::class, RoleInUse::class], 'audit' => AuditClassification::Write],
            name: 'delete_role',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class RoleResource implements ReportsRead, Versioned
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        #[ApiProperty(required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $tenantId,
        #[ApiProperty(required: true, description: 'The name the tenant gave the role, null for a default role.')]
        public ?string $name,
        #[ApiProperty(required: true, description: 'The default role this is, null for a role of the tenant\'s own.', schema: RolesResource::DEFAULT_ROLE)]
        public ?string $defaultRole,
        #[ApiProperty(required: true, description: 'The permissions the role holds, in the order of the catalog.', schema: RolesResource::PERMISSIONS)]
        public array $permissions,
        #[ApiProperty(readable: false, writable: false)]
        private int $version,
    ) {}

    public static function fromView(RoleView $view): self
    {
        return new self((string) $view->id, (string) $view->tenantId, $view->name, $view->defaultRole, $view->permissions, $view->version);
    }

    public function version(): int
    {
        return $this->version;
    }

    public function readIds(): array
    {
        return [Ulid::fromString($this->id)];
    }
}

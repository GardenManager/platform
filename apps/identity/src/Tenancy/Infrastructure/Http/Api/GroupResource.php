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
use GardenManager\Identity\Tenancy\Application\Dto\ChangeGroupInput;
use GardenManager\Identity\Tenancy\Application\Dto\CreateGroupInput;
use GardenManager\Identity\Tenancy\Application\View\GroupView;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Concurrency\Versioned;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A group of the tenant of the URL.
 */
#[ApiResource(
    shortName: 'Group',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/groups/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'A group of the tenant with the number of its members.',
            provider: GroupProvider::class,
            extraProperties: ['problems' => [GroupNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'identity.group', id: 'id')],
            name: 'group',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/groups',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'Creates a group of the tenant.',
            openapi: new Operation(
                summary: 'Create a group of the tenant.',
                description: 'The group has no members. Its name is one that no other group of the tenant has.',
                requestBody: new RequestBody('The new group.', new ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['name' => GroupsResource::NAME, 'description' => GroupsResource::DESCRIPTION],
                    'required' => ['name'],
                ]]]), true),
            ),
            input: CreateGroupInput::class,
            read: false,
            processor: CreateGroupProcessor::class,
            extraProperties: ['problems' => [GroupNameTaken::class], 'audit' => AuditClassification::Write],
            name: 'create_group',
        ),
        new Patch(
            uriTemplate: '/tenants/{tenantId}/groups/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Changes the name or the description of a group of the tenant.',
            openapi: new Operation(
                summary: 'Change the name or the description of a group.',
                description: 'A field that is missing or null stays; an empty description removes it.',
                requestBody: new RequestBody('What changes of the group.', new ArrayObject(['application/merge-patch+json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => ['string', 'null']] + GroupsResource::NAME,
                        'description' => ['type' => ['string', 'null']] + GroupsResource::DESCRIPTION,
                    ],
                ]]]), true),
            ),
            input: ChangeGroupInput::class,
            read: false,
            processor: ChangeGroupProcessor::class,
            extraProperties: ['problems' => [GroupNotFound::class, GroupNameTaken::class], 'audit' => AuditClassification::Write],
            name: 'change_group',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/groups/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            description: 'Deletes a group of the tenant and the assignments of its roles.',
            parameters: ['confirm' => new QueryParameter(
                schema: ['type' => 'boolean', 'default' => false],
                description: 'Deletes the group also when it has members, who lose what it gave them, or holds a role; without it such a request is a 409 group-in-use problem.',
                required: false,
                constraints: [new Assert\Choice(choices: [DeleteGroupProcessor::CONFIRMED, 'false', false])],
            )],
            openapi: new Operation(
                summary: 'Delete a group.',
                description: 'Its members stay members of the tenant and lose what the group gave them at their next request. A group that has members or holds a role is deleted only with confirm=true.',
            ),
            output: false,
            read: false,
            processor: DeleteGroupProcessor::class,
            extraProperties: ['problems' => [GroupNotFound::class, GroupInUse::class], 'audit' => AuditClassification::Write],
            name: 'delete_group',
        ),
    ],
)]
final readonly class GroupResource implements ReportsRead, Versioned
{
    public function __construct(
        #[ApiProperty(required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $tenantId,
        #[ApiProperty(required: true)]
        public string $name,
        #[ApiProperty(required: true, description: 'What the group is for, empty when nobody said.')]
        public string $description,
        #[ApiProperty(required: true)]
        public int $memberCount,
        #[ApiProperty(readable: false, writable: false)]
        private int $version,
    ) {}

    public static function fromView(GroupView $view): self
    {
        return new self((string) $view->id, (string) $view->tenantId, $view->name, $view->description, $view->memberCount, $view->revision);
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

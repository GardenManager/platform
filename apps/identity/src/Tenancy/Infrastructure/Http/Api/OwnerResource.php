<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
use GardenManager\Identity\Tenancy\Application\Dto\TransferOwnershipInput;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\OwnershipChangeNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantLastOwner;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnerNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantOwnersFull;
use GardenManager\Platform\Api\Audit\AuditClassification;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * An owner of the tenant of the URL. The answers have no body.
 */
#[ApiResource(
    shortName: 'Owner',
    operations: [
        new Put(
            uriTemplate: '/tenants/{tenantId}/owners/{userId}',
            uriVariables: ['tenantId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'userId' => Requirement::UUID],
            status: 204,
            description: 'Makes a member of the tenant an owner of it.',
            openapi: new Operation(
                summary: 'Make a member an owner of the tenant.',
                description: 'The member, by the principal id, holds every permission of the tenant from their next request on and may demote and remove every other owner; one who is an owner already changes nothing. A tenant has at most 10 owners. Only an owner of the tenant or an admin of its organization may do it.',
                responses: [
                    204 => new Response('The user is an owner of the tenant.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: PromoteMemberProcessor::class,
            extraProperties: ['problems' => [MembershipNotFound::class, OwnershipChangeNotAllowed::class, TenantOwnersFull::class], 'audit' => AuditClassification::Write],
            name: 'promote_member',
        ),
        new Delete(
            uriTemplate: '/tenants/{tenantId}/owners/{userId}',
            uriVariables: ['tenantId', 'userId'],
            requirements: ['tenantId' => Requirement::ULID, 'userId' => Requirement::UUID],
            description: 'Makes an owner of the tenant a member of it.',
            openapi: new Operation(
                summary: 'Make an owner a member of the tenant.',
                description: 'The owner, by the principal id, stays a member with their groups and roles and loses the permissions of an owner from their next request on, unless they administer the organization. The last owner stays. Only an owner of the tenant or an admin of its organization may do it; an owner may demote themselves.',
                responses: [
                    204 => new Response('The user is a member of the tenant and no owner.'),
                ],
            ),
            output: false,
            read: false,
            processor: DemoteOwnerProcessor::class,
            extraProperties: ['problems' => [MembershipNotFound::class, TenantOwnerNotFound::class, OwnershipChangeNotAllowed::class, TenantLastOwner::class], 'audit' => AuditClassification::Write],
            name: 'demote_owner',
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/transfer-ownership',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            status: 204,
            description: 'Makes a member of the tenant an owner in place of an owner.',
            openapi: new Operation(
                summary: 'Transfer the ownership of the tenant.',
                description: 'The member of toUserId becomes an owner and the owner of fromUserId a member, who keeps their groups and roles, both or neither. The last owner may be replaced. Only an owner of the tenant or an admin of its organization may do it, for any owner.',
                requestBody: new RequestBody('The owner and who replaces them, by their principal ids.', new ArrayObject(['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['fromUserId' => ['type' => 'string', 'format' => 'uuid'], 'toUserId' => ['type' => 'string', 'format' => 'uuid']],
                    'required' => ['fromUserId', 'toUserId'],
                ]]]), true),
                responses: [
                    204 => new Response('The ownership moved to the member.'),
                ],
            ),
            input: TransferOwnershipInput::class,
            output: false,
            read: false,
            processor: TransferOwnershipProcessor::class,
            extraProperties: ['problems' => [MembershipNotFound::class, TenantOwnerNotFound::class, AlreadyOwner::class, OwnershipChangeNotAllowed::class], 'audit' => AuditClassification::Write],
            name: 'transfer_ownership',
        ),
    ],
)]
final readonly class OwnerResource
{
    public function __construct(
        public string $tenantId,
        public string $userId,
    ) {}
}

<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use GardenManager\Web\Tenancy\Application\View\MembershipExit;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;

/**
 * The membership of the signed-in user in the tenant of the page. Only an owner and an admin of the organization hold
 * can_manage_tenant, so nobody else is asked about, and they may read the members and the owners.
 */
final readonly class MyMembership
{
    public function __construct(
        private CurrentTenant $tenant,
        private TenantPermissions $permissions,
        private MemberApi $members,
        private Security $security,
    ) {}

    /**
     * @throws ApiException
     */
    #[HandlesApiFailures(reason: 'A user whose membership ended after the page began is no member.')]
    public function exit(): MembershipExit
    {
        $tenant = $this->tenant->get();
        if ($tenant->isAdministered()) {
            return MembershipExit::NoMember;
        }
        if (!$this->permissions->holds('can_manage_tenant')) {
            return MembershipExit::LosesTenant;
        }
        try {
            $member = $this->members->member($tenant->id, Uuid::fromString($this->userId()));
        } catch (ApiNotFound) {
            return MembershipExit::NoMember;
        }

        return match (true) {
            'owner' === $member->member->membership && count($this->members->owners($tenant->id)) < 2 => MembershipExit::LastOwner,
            $member->administersTheOrganization() => MembershipExit::KeepsTenant,
            default => MembershipExit::LosesTenant,
        };
    }

    public function userId(): string
    {
        return $this->security->getUser()?->getUserIdentifier() ?? throw new LogicException('A page of a tenant has a signed-in user.');
    }
}

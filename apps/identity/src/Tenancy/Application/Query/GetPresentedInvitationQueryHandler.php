<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\PresentedInvitationView;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\Query\GetUserNameQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetPresentedInvitationQueryHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private QueryBus $queries,
        private ClockInterface $clock,
    ) {}

    public function __invoke(GetPresentedInvitationQuery $query): PresentedInvitationView
    {
        $user = $this->queries->ask(new GetCurrentUserQuery($query->principal));
        $tenant = $this->tenants->find($query->tenantId) ?? throw TenantNotFound::tenant($query->tenantId);
        $invitation = $this->invitations->findByToken($query->tenantId, $query->tokenHash) ?? throw InvitationNotFound::forToken();
        $invitation->assertAcceptable($this->clock->now());

        return new PresentedInvitationView(
            $invitation->id(),
            $tenant->tenantId(),
            $tenant->name(),
            $this->queries->ask(new GetUserNameQuery($query->principal, $invitation->inviterId()))->displayName,
            $invitation->expiresAt(),
            null !== $this->memberships->ofUser($query->tenantId, $user->principalId),
        );
    }
}

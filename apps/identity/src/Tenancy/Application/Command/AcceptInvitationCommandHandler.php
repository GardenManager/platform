<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\InvitationAnswers;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Exception\AlreadyMember;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AcceptInvitationCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private QueryBus $queries,
        private TenancyEvents $events,
        private InvitationAnswers $answers,
        private TenancyAccess $access,
        private PermissionAudit $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * The lock of the tenant lets its invitations be accepted one at a time, so that a user who accepts two of them
     * becomes a member once; that of the invitation keeps a resend or a revocation from changing it meanwhile.
     */
    public function __invoke(AcceptInvitationCommand $command): void
    {
        $user = $this->queries->ask(new GetCurrentUserQuery($command->principal));
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $invitation = $this->invitations->findByTokenForUpdate($command->tenantId, $command->tokenHash) ?? throw InvitationNotFound::forToken();
        $now = $this->clock->now();
        $invitation->assertAcceptable($now);
        if (null !== $this->memberships->ofUser($command->tenantId, $user->principalId)) {
            throw AlreadyMember::of($command->tenantId, $user->principalId);
        }

        $membership = Membership::member($tenant, Membership::newId(), $user->principalId, $now);
        $this->memberships->add($membership);
        $invitation->accept($now);
        $this->answers->eraseAddress($invitation);
        $this->events->membershipCreated($membership);
        $this->events->invitationAccepted($invitation, $membership);
        $this->audit->granted($membership);
        $this->access->grantAfterCommit($membership);
    }
}

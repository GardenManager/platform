<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\InviteeAlreadyMember;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use Symfony\Component\Uid\Ulid;

/**
 * Sends the link of an invitation in the name of the principal of the command, within the limits, to nobody who is a
 * member already.
 */
final readonly class InvitationDelivery
{
    public function __construct(
        private QueryBus $queries,
        private MembershipRepository $memberships,
        private InvitationLimits $limits,
        private InvitationEmails $emails,
    ) {}

    /**
     * @param string $address in the form of Invitation::address()
     *
     * @throws InviteeAlreadyMember when the address is that of a member of the tenant
     */
    public function assertNoMember(Ulid $tenantId, string $address): void
    {
        if ($this->memberships->hasAddress($tenantId, $address)) {
            throw InviteeAlreadyMember::of($tenantId);
        }
    }

    /**
     * The user who sends an email of the tenant, whose user record has to exist, once the email is counted.
     */
    public function sender(Principal $principal, Tenant $tenant): UserView
    {
        $sender = $this->queries->ask(new GetCurrentUserQuery($principal));
        $this->limits->countEmail($sender->principalId, $tenant->tenantId());

        return $sender;
    }

    public function send(Invitation $invitation, InvitationToken $token, Tenant $tenant, UserView $sender): void
    {
        $this->emails->send($invitation, $token, $tenant->name(), $sender->displayName);
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;

/**
 * Sends the link of an invitation in the name of the principal of the command, within the limits.
 */
final readonly class InvitationDelivery
{
    public function __construct(
        private QueryBus $queries,
        private InvitationLimits $limits,
        private InvitationEmails $emails,
    ) {}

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

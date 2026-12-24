<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application;

use Symfony\Component\Uid\Uuid;

/**
 * The audit log of the cell for what users do with their sessions, written in the transaction of the command, whose
 * principal is the actor.
 */
interface AuthenticationAudit
{
    /**
     * @param Uuid $userId the principal id of the user
     */
    public function loggedIn(Uuid $userId): void;

    /**
     * @param Uuid $userId the principal id of the user
     */
    public function loggedOut(Uuid $userId): void;
}

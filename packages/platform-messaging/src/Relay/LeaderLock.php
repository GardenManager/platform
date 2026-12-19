<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use Doctrine\DBAL\Exception as DbalException;

/**
 * The lock that makes one relay of a service the leader, the only one that publishes.
 */
interface LeaderLock
{
    /**
     * Takes the lock unless another relay holds it; true while this relay holds it.
     */
    public function acquire(): bool;

    /**
     * Whether this relay still holds the lock, as the database sees it. A failure of the database loses the lock and
     * is thrown.
     *
     * @throws DbalException
     */
    public function held(): bool;

    /**
     * Gives the lock up, for another relay to take.
     */
    public function release(): void;

    /**
     * Forgets the lock after a failure of its connection, whose end releases it.
     */
    public function lose(): void;
}

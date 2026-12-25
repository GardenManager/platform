<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\RetryableException;
use Throwable;

/**
 * Tells the failures that say nothing about the work itself, of the database or marked with TransientFailure, from all
 * others: work that failed so is tried again for as long as it takes.
 */
final class TransientFailures
{
    /**
     * Whether the failure or one of its causes is transient.
     */
    public static function include(Throwable $failure): bool
    {
        for ($cause = $failure; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof TransientFailure || $cause instanceof RetryableException || $cause instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }
}

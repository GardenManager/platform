<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Domain\Exception;

use DateTimeImmutable;
use RuntimeException;

/**
 * The invitation expired before its email was sent, so its link leads nowhere.
 */
final class InvitationExpired extends RuntimeException
{
    public function __construct(DateTimeImmutable $expiredAt)
    {
        parent::__construct(sprintf('The invitation expired at %s, before its email was sent.', $expiredAt->format(DATE_RFC3339)));
    }
}

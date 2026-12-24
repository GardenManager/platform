<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Audit;

/**
 * How the audit log treats the requests of a route.
 */
enum AuditClassification: string
{
    /** A read that is recorded in the transaction of the request; no answer leaves without its record. */
    case SensitiveRead = 'sensitive-read';

    /** A read that is sent to the audit log after the answer, best effort. */
    case StandardRead = 'standard-read';

    /** A change, which its command records. */
    case Write = 'write';

    /** Nothing is recorded, for a reason. */
    case NotAudited = 'not-audited';

    public function isRead(): bool
    {
        return self::SensitiveRead === $this || self::StandardRead === $this;
    }
}

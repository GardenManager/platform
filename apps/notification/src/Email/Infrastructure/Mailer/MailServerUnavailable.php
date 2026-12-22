<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Mailer;

use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;

/**
 * The mail server cannot be reached or takes no email at the moment, whatever the email.
 */
final class MailServerUnavailable extends RuntimeException implements TransientFailure {}

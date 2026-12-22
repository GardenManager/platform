<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Mailer;

use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use RuntimeException;

/**
 * The mail server cannot be reached or takes no email at the moment, whatever the email: a refused connection, sign-in or
 * sender, or a reply that closes the connection.
 */
final class MailServerUnavailable extends RuntimeException implements TransientFailure {}

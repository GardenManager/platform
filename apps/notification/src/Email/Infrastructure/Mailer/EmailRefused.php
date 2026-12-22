<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Mailer;

use RuntimeException;

/**
 * The mail server will never take the email: it answered its recipient or its content with a 5xx reply, or the address is none it could be sent to.
 */
final class EmailRefused extends RuntimeException {}

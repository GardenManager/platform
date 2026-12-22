<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Infrastructure\Mailer;

use RuntimeException;

/**
 * The mail server did not take this email now and answered its recipient or its content with a 4xx reply; it may take it later.
 */
final class EmailDeferred extends RuntimeException {}

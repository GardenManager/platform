<?php

declare(strict_types=1);

namespace GardenManager\Notification\Email\Application;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;

interface EmailSender
{
    /**
     * Returns once the mail server accepted the email, and throws when it did not. No exception it throws names the
     * recipient or the content of the email.
     */
    public function send(OutgoingEmail $email): void;
}

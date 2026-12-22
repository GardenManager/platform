<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Fixture\Email;

use GardenManager\Notification\Email\Application\Dto\OutgoingEmail;
use GardenManager\Notification\Email\Application\EmailSender;
use GardenManager\PHPStan\WorkerState;

#[WorkerState(reason: 'A test creates one of its own.')]
final class RecordingEmailSender implements EmailSender
{
    /** @var list<OutgoingEmail> */
    public array $sent = [];

    public function send(OutgoingEmail $email): void
    {
        $this->sent[] = $email;
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Fixture\Mailer;

use Closure;
use GardenManager\PHPStan\WorkerState;
use LogicException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * The mail server of the tests: it keeps the emails it accepted across the kernels of a test, until clear(), and
 * answers each email with $answer, which throws to refuse it.
 */
#[WorkerState(reason: 'The test harness reads the emails across the events of a consumer and clears them between tests.')]
final class RecordingTransport extends AbstractTransport
{
    /** @var list<Email> */
    private static array $accepted = [];
    /** @var (Closure(): void)|null */
    private static ?Closure $answer = null;

    /**
     * @param (Closure(): void)|null $answer
     */
    public static function clear(?Closure $answer = null): void
    {
        self::$accepted = [];
        self::$answer = $answer;
    }

    /**
     * @return list<Email>
     */
    public static function accepted(): array
    {
        return self::$accepted;
    }

    public function __toString(): string
    {
        return 'recording://default';
    }

    protected function doSend(SentMessage $message): void
    {
        if (null !== self::$answer) {
            (self::$answer)();
        }
        $email = $message->getOriginalMessage();
        self::$accepted[] = $email instanceof Email ? $email : throw new LogicException('Expected an email.');
    }
}

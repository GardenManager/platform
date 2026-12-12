<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Throwable;

/**
 * Keeps the exception of the last failed request.
 */
final class ExceptionRecorder
{
    public ?Throwable $exception = null;

    public function __invoke(ExceptionEvent $event): void
    {
        $this->exception = $event->getThrowable();
    }
}

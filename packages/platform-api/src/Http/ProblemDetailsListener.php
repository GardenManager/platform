<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Http;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Throwable;

/**
 * Turns every exception of a request into a problem response. It runs after the security listeners,
 * which turn authentication failures into HTTP exceptions, and after the framework has logged the exception,
 * and before API Platform and the framework render one themselves.
 *
 * The message of an exception reaches the client only for a ProblemException, or in debug mode.
 */
final readonly class ProblemDetailsListener
{
    public const int PRIORITY = -64;

    /**
     * @param array<class-string, int> $exceptionStatus statuses of exceptions from other libraries, such as a serializer failure
     */
    public function __construct(
        private bool $debug,
        private array $exceptionStatus = [],
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $event->setResponse($this->problem($event->getThrowable())->toResponse());
    }

    public function problem(Throwable $exception): Problem
    {
        if ($exception instanceof ProblemException) {
            return new Problem($exception->status(), $exception->type(), $exception->title(), $exception->getMessage());
        }
        if ($exception instanceof ValidationFailedException) {
            $violations = [];
            foreach ($exception->getViolations() as $violation) {
                $violations[] = [
                    'propertyPath' => $violation->getPropertyPath(),
                    'code' => $violation->getCode(),
                    'message' => (string) $violation->getMessage(),
                ];
            }

            return new Problem(422, 'validation-failed', 'Validation failed', extensions: ['violations' => $violations]);
        }
        if ($exception instanceof HttpExceptionInterface) {
            /** @var array<string, list<string>|string> $headers */
            $headers = $exception->getHeaders();

            return Problem::forStatus($exception->getStatusCode(), $this->detail($exception), $headers);
        }
        foreach ($this->exceptionStatus as $class => $status) {
            if ($exception instanceof $class) {
                return Problem::forStatus($status, $this->detail($exception));
            }
        }

        return Problem::forStatus(500, $this->detail($exception));
    }

    private function detail(Throwable $exception): ?string
    {
        return $this->debug && '' !== $exception->getMessage() ? $exception->getMessage() : null;
    }
}

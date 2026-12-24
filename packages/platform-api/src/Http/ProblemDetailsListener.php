<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Http;

use ApiPlatform\Validator\Exception\ConstraintViolationListAwareExceptionInterface;
use GardenManager\Platform\Api\Exception\ProblemException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\ValidationFailedException as MessageValidationFailed;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException as ValueValidationFailed;
use Throwable;

/**
 * Turns every exception of a request into a problem response.
 *
 * onProblemException() answers a ProblemException early and logs it as a warning with its context, so that the
 * framework does not log it again. __invoke() answers every other exception after the security listeners,
 * which turn authentication failures into HTTP exceptions, and after the framework has logged it, and before
 * API Platform and the framework render one themselves.
 *
 * The message of an exception reaches the client only for a ProblemException, or in debug mode.
 */
final readonly class ProblemDetailsListener
{
    public const int PROBLEM_EXCEPTION_PRIORITY = 8;
    public const int PRIORITY = -64;

    /** The problem of a failed validation. */
    public const string VALIDATION_TYPE = 'validation-failed';
    public const string VALIDATION_TITLE = 'Validation failed';

    /**
     * @param array<class-string, int> $exceptionStatus statuses of exceptions from other libraries, such as a serializer failure
     */
    public function __construct(
        private bool $debug,
        private array $exceptionStatus = [],
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function onProblemException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof ProblemException) {
            return;
        }
        // A "{exception}" that a client put into the message must not expand to the exception in the context.
        $message = str_replace('{exception}', '{ exception }', $exception->getMessage());
        $this->logger->warning($message, ['exception' => $exception, 'problem_type' => $exception->type()] + $exception->context());
        $event->setResponse($this->problem($exception)->toResponse());
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $event->setResponse($this->problem($event->getThrowable())->toResponse());
    }

    public function problem(Throwable $exception): Problem
    {
        if ($exception instanceof ProblemException) {
            $retryAfter = $exception->retryAfter();

            return new Problem(
                $exception->status(),
                $exception->type(),
                $exception->title(),
                $exception->getMessage(),
                $exception->extensions(),
                null === $retryAfter ? [] : ['Retry-After' => (string) $retryAfter],
            );
        }
        $violations = $this->violations($exception);
        if (null !== $violations) {
            return new Problem(422, self::VALIDATION_TYPE, self::VALIDATION_TITLE, extensions: ['violations' => $violations]);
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

    /**
     * The violations of a failed validation of a message, a value or an API Platform resource; null for any other exception.
     *
     * @return list<array{propertyPath: string, code: string|null, message: string}>|null
     */
    private function violations(Throwable $exception): ?array
    {
        $list = match (true) {
            $exception instanceof MessageValidationFailed, $exception instanceof ValueValidationFailed => $exception->getViolations(),
            $exception instanceof ConstraintViolationListAwareExceptionInterface => $exception->getConstraintViolationList(),
            default => null,
        };
        if (!$list instanceof ConstraintViolationListInterface) {
            return null;
        }
        $violations = [];
        foreach ($list as $violation) {
            $violations[] = [
                'propertyPath' => $violation->getPropertyPath(),
                'code' => $violation->getCode(),
                'message' => (string) $violation->getMessage(),
            ];
        }

        return $violations;
    }

    private function detail(Throwable $exception): ?string
    {
        return $this->debug && '' !== $exception->getMessage() ? $exception->getMessage() : null;
    }
}

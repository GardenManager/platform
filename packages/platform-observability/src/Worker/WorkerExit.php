<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Worker;

use GardenManager\PHPStan\WorkerState;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Throwable;

use function OpenTelemetry\Instrumentation\hook;

/**
 * Answers a request that calls exit() or die() with an error. FrankenPHP ends the worker script then, runs its shutdown
 * functions inside the request and answers 200 with what was sent so far. The shutdown function here drops the output
 * and the headers that were not sent yet and hands WorkerExited to the exception handler, as Symfony does with a fatal
 * error: the application rolls back, logs it and answers its 500. An answer whose headers were sent, and one with a 5xx
 * status of its own, such as that of dd(), reaches the client as it is, and WorkerExited is only logged.
 */
#[WorkerState(reason: 'Whether the worker is answering a request, which every request sets at its start and its end.')]
final class WorkerExit
{
    private const string REQUEST_SAPI = 'frankenphp';
    /** The errors that end a script, which the error handler of Symfony answers. */
    private const int FATAL_ERRORS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR;

    private static bool $registered = false;
    private static bool $answering = false;

    /**
     * Called once per worker script, before its first request.
     */
    public static function register(): void
    {
        if (self::$registered || self::REQUEST_SAPI !== \PHP_SAPI) {
            return;
        }
        self::$registered = true;
        hook(
            Kernel::class,
            'handle',
            pre: static function (): void {
                // PHP keeps an exception that left the callback of an earlier request as its last error.
                error_clear_last();
                self::$answering = true;
            },
            /** @param array<mixed> $params */
            post: static function (Kernel $kernel, array $params, mixed $response, ?Throwable $exception): void {
                self::$answering = null === $exception;
            },
        );
        // The runner terminates the kernel once the response was sent.
        hook(Kernel::class, 'terminate', pre: static function (): void {
            self::$answering = false;
        });
        register_shutdown_function(self::answer(...));
    }

    private static function answer(): void
    {
        if (!self::$answering || 0 !== ((error_get_last()['type'] ?? 0) & self::FATAL_ERRORS)) {
            return;
        }
        self::$answering = false;
        if (headers_sent() || (int) http_response_code() >= 500) {
            Response::closeOutputBuffers(0, true);
            flush();
            ob_start(static fn(): string => '');
            self::handle();
            ob_end_clean();

            return;
        }
        Response::closeOutputBuffers(0, false);
        header_remove();
        // Unlike http_response_code(), it also replaces the status line that Response::send() may have written.
        header('Content-Type: text/html', response_code: 500);
        self::handle();
    }

    private static function handle(): void
    {
        $handler = get_exception_handler();
        if (null !== $handler) {
            $handler(new WorkerExited());
        }
    }
}

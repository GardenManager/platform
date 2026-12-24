<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Presentation;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The generic texts of web's error pages and toasts: a page of 403, of 404 and of 429 has its own, any other
 * status is a failure that the user can only retry.
 */
final class ErrorTexts
{
    public static function title(int $status): TranslatableMessage
    {
        return match ($status) {
            403 => new TranslatableMessage('forbidden.title', domain: 'error'),
            404 => new TranslatableMessage('not_found.title', domain: 'error'),
            429 => new TranslatableMessage('too_many.title', domain: 'error'),
            default => new TranslatableMessage('server_error.title', domain: 'error'),
        };
    }

    public static function description(int $status): TranslatableMessage
    {
        return match ($status) {
            403 => new TranslatableMessage('forbidden.description', domain: 'error'),
            404 => new TranslatableMessage('not_found.description', domain: 'error'),
            429 => self::wait(null),
            default => new TranslatableMessage('server_error.description', domain: 'error'),
        };
    }

    /**
     * The text of a request over a limit, with the seconds after which it is let through again when they are known.
     */
    public static function wait(?int $seconds): TranslatableMessage
    {
        return null === $seconds || $seconds < 1
            ? new TranslatableMessage('too_many.description', domain: 'error')
            : new TranslatableMessage('too_many.wait', ['seconds' => $seconds], 'error');
    }

    /**
     * The text of a toast of a failure without a text of its own.
     */
    public static function toast(): TranslatableMessage
    {
        return new TranslatableMessage('toast.failed', domain: 'error');
    }

    /**
     * The reference a user can quote: the trace of the request.
     */
    public static function reference(string $traceId): TranslatableMessage
    {
        return new TranslatableMessage('page.reference', ['trace_id' => $traceId], 'error');
    }
}

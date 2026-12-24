<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\Query;

use Symfony\Component\HttpFoundation\Request;

/**
 * Marks a request that Symfony's exception page answers, as in development, in place of the error page of web.
 */
final class ExceptionPage
{
    private const string ATTRIBUTE = '_error_exception_page';

    public static function mark(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    public static function answers(Request $request): bool
    {
        return true === $request->attributes->get(self::ATTRIBUTE);
    }
}

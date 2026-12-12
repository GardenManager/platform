<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\UX\Turbo\TurboBundle;

/**
 * What a request of Turbo or of a Live Component can show of a failure.
 */
final class TurboRequest
{
    /**
     * A re-render or an action of a Live Component.
     */
    public static function isLive(Request $request): bool
    {
        return $request->attributes->has('_live_component')
            || str_contains((string) $request->headers->get('Accept'), 'application/vnd.live-component+html');
    }

    /**
     * The id of the Turbo Frame that the request loads, or null.
     */
    public static function frame(Request $request): ?string
    {
        $frame = trim((string) $request->headers->get('Turbo-Frame'));

        return '' === $frame ? null : $frame;
    }

    /**
     * Whether the page that sent the request stays and can show a toast: a Live Component, or a submission of Turbo
     * that takes a Turbo Stream.
     */
    public static function keepsPage(Request $request): bool
    {
        return self::isLive($request)
            || (!$request->isMethodSafe() && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat());
    }
}

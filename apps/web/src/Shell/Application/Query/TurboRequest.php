<?php

declare(strict_types=1);

namespace GardenManager\Web\Shell\Application\Query;

use Symfony\Component\HttpFoundation\Request;
use Symfony\UX\Turbo\TurboBundle;

/**
 * What a request of Turbo or of a Live Component asks for, and what its answer can show.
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
     * Whether Turbo takes a Turbo Stream as the answer, as it does for a form it submits.
     */
    public static function takesStream(Request $request): bool
    {
        return str_contains((string) $request->headers->get('Accept'), TurboBundle::STREAM_MEDIA_TYPE);
    }

    /**
     * Whether the answer changes a part of the page and leaves its URL: a Turbo Frame, a request that takes a Turbo
     * Stream, or a Live Component.
     */
    public static function isPartial(Request $request): bool
    {
        return null !== self::frame($request) || self::takesStream($request) || self::isLive($request);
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

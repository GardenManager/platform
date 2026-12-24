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
     * Whether a script of the page fetches the answer and cannot follow a redirect to the provider: Turbo, with a visit,
     * a form, a Turbo Frame or the prefetch of a link, or a Live Component.
     */
    public static function isFetched(Request $request): bool
    {
        return $request->headers->has('X-Turbo-Request-Id') || null !== self::frame($request) || self::takesStream($request) || self::isLive($request);
    }

    /**
     * Whether the request only prefetches a page the user may open next, as Turbo does when the pointer rests on a link
     * (X-Sec-Purpose) and a browser for a speculation rule (Sec-Purpose). Turbo shows the answer when the link is
     * clicked soon after, without another request.
     */
    public static function isPrefetch(Request $request): bool
    {
        return array_any(['X-Sec-Purpose', 'Sec-Purpose'], fn($header) => str_contains(strtolower((string) $request->headers->get($header)), 'prefetch'));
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

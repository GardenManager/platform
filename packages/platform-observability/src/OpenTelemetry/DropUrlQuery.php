<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;

/**
 * Leaves the query and the fragment out of the URL attributes of a span as it ends, so that they do not carry what a
 * URL does, such as the code of an OIDC callback; the message of a recorded exception can still name a URL. The HTTP
 * client instrumentation sets the URL of a call only once the call resolved it, hence the end and not the start.
 */
final class DropUrlQuery implements ExtendedSpanProcessorInterface
{
    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}

    public function onEnding(ReadWriteSpanInterface $span): void
    {
        $url = $span->getAttribute(UrlAttributes::URL_FULL);
        if (is_string($url)) {
            $span->setAttribute(UrlAttributes::URL_FULL, self::withoutQuery($url));
        }
        if (null !== $span->getAttribute(UrlAttributes::URL_QUERY)) {
            $span->setAttribute(UrlAttributes::URL_QUERY, null);
        }
        if (null !== $span->getAttribute(UrlAttributes::URL_FRAGMENT)) {
            $span->setAttribute(UrlAttributes::URL_FRAGMENT, null);
        }
    }

    public function onEnd(ReadableSpanInterface $span): void {}

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public static function withoutQuery(string $url): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $url);
    }
}

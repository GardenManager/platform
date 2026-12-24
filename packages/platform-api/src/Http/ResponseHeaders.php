<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Http;

use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Lets no client guess the content type of an answer of the API, and no cache store one.
 */
final readonly class ResponseHeaders
{
    /**
     * After every listener that chooses the headers of an answer.
     */
    public const int PRIORITY = -1024;

    public function __invoke(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getResponse()->headers->set('X-Content-Type-Options', 'nosniff');
            $event->getResponse()->headers->set('Cache-Control', 'no-store');
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Concurrency;

use LogicException;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The If-Match of every PATCH: a request without one is a 428 problem, and a PATCH that succeeds although nothing read
 * its ExpectedVersion fails before its transaction commits.
 */
final readonly class ConditionalRequests
{
    public const string HEADER = 'If-Match';
    public const string EXPECTED = '_expected_version';
    public const string READ = '_expected_version_read';

    /**
     * After the authentication and the tenant gates, as IdempotencyKeys.
     */
    public const int REQUEST_PRIORITY = 4;

    /**
     * Before the request transaction commits, at -2048.
     */
    public const int RESPONSE_PRIORITY = -1024;

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('PATCH')) {
            return;
        }
        $tag = trim($request->headers->get(self::HEADER) ?? '');
        if ('' === $tag || '*' === $tag) {
            throw IfMatchMissing::ofRequest();
        }
        $request->attributes->set(self::EXPECTED, EntityTag::version($tag));
    }

    public function onResponse(ResponseEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        if ($event->isMainRequest() && $attributes->has(self::EXPECTED) && true !== $attributes->get(self::READ) && $event->getResponse()->isSuccessful()) {
            throw new LogicException(sprintf('The route "%s" changed a resource without comparing its version; pass ExpectedVersion to the command.', $attributes->getString('_route')));
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use LogicException;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The Idempotency-Key of a POST to a route whose defaults set ROUTE_DEFAULT: the first request with a key claims it
 * for its principal and records its answer in its own transaction; a later request of the principal with the same
 * key, method, path and body gets that answer again, marked with Idempotency-Replayed, until the retention ends, and
 * one with another method, path or body a 422 problem. A request without the header runs as usual.
 */
final readonly class IdempotencyKeys
{
    public const string HEADER = 'Idempotency-Key';
    public const string REPLAYED_HEADER = 'Idempotency-Replayed';
    public const string ROUTE_DEFAULT = '_idempotency_key';
    public const int MAX_KEY_LENGTH = 255;

    /**
     * After the request transaction of platform-persistence, at 6, and the tenant status gate, at 5.
     */
    public const int REQUEST_PRIORITY = 4;

    /**
     * Before the request transaction commits, at -2048.
     */
    public const int RESPONSE_PRIORITY = -1024;

    private const string CLAIM = '_idempotency_key_claim';

    public function __construct(
        private IdempotencyStore $store,
        private TokenStorageInterface $tokens,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $key = $request->headers->get(self::HEADER);
        if (!$event->isMainRequest() || !$request->isMethod('POST') || true !== $request->attributes->get(self::ROUTE_DEFAULT) || null === $key) {
            return;
        }
        if (1 !== preg_match(sprintf('/^[\x21-\x7E]{1,%d}$/', self::MAX_KEY_LENGTH), $key)) {
            throw InvalidIdempotencyKey::malformed();
        }
        $principal = $this->tokens->getToken()?->getUserIdentifier() ?? '';
        if ('' === $principal) {
            throw new LogicException(sprintf('The route "%s" takes an idempotency key, which belongs to a principal, but the request is not authenticated.', $request->attributes->getString('_route')));
        }
        $fingerprint = hash('sha256', implode("\n", [$request->getMethod(), $request->getPathInfo(), $request->getQueryString() ?? '', $request->getContent()]));

        $recorded = $this->store->claim($principal, $key, $fingerprint);
        if (null === $recorded) {
            $request->attributes->set(self::CLAIM, [$principal, $key]);

            return;
        }
        if (!hash_equals($recorded->fingerprint, $fingerprint)) {
            throw IdempotencyKeyReused::forAnotherRequest($key);
        }
        $event->setResponse($recorded->replay());
    }

    public function onResponse(ResponseEvent $event): void
    {
        $claim = $event->getRequest()->attributes->get(self::CLAIM);
        if ($event->isMainRequest() && is_array($claim) && is_string($claim[0] ?? null) && is_string($claim[1] ?? null)) {
            $this->store->record($claim[0], $claim[1], $event->getResponse());
        }
    }
}

<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request that claimed an idempotency key, with the answer it recorded.
 */
final readonly class RecordedRequest
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $fingerprint,
        public int $status,
        public array $headers,
        public string $body,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * The recorded answer, marked as a replay.
     */
    public function replay(): Response
    {
        return new Response($this->body, $this->status, [IdempotencyKeys::REPLAYED_HEADER => 'true'] + $this->headers);
    }
}

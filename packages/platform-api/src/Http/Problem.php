<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An RFC 9457 problem: the members type, title, status, an optional detail and extension members.
 */
final readonly class Problem
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param array<string, mixed>                $extensions
     * @param array<string, list<string>|string> $headers
     */
    public function __construct(
        public int $status,
        public string $type,
        public string $title,
        public ?string $detail = null,
        public array $extensions = [],
        public array $headers = [],
    ) {}

    /**
     * A problem without a type of its own: the type is the slug of the status text, "not-found" for 404.
     *
     * @param array<string, list<string>|string> $headers
     */
    public static function forStatus(int $status, ?string $detail = null, array $headers = []): self
    {
        $text = Response::$statusTexts[$status] ?? null;
        if (null === $text) {
            return new self($status, 'http-' . $status, 'Unknown Status', $detail, headers: $headers);
        }

        return new self($status, trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text)), '-'), $text, $detail, headers: $headers);
    }

    public function toResponse(): JsonResponse
    {
        $body = ['type' => $this->type, 'title' => $this->title, 'status' => $this->status];
        if (null !== $this->detail) {
            $body['detail'] = $this->detail;
        }

        return new JsonResponse($body + $this->extensions, $this->status, ['Content-Type' => self::CONTENT_TYPE] + $this->headers);
    }
}

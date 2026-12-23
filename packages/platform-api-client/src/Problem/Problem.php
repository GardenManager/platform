<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Problem;

/**
 * An RFC 9457 problem as a service API answered it: the status of the response, the members type, title and detail,
 * the violations of a failed validation, every other member and the seconds of its Retry-After.
 */
final readonly class Problem
{
    public const string CONTENT_TYPE = 'application/problem+json';
    /** The type of a problem without a type member. */
    public const string DEFAULT_TYPE = 'about:blank';

    /**
     * @param list<Violation>      $violations
     * @param array<string, mixed> $extensions
     */
    public function __construct(
        public int $status,
        public string $type,
        public string $title,
        public ?string $detail = null,
        public array $violations = [],
        public array $extensions = [],
        public ?int $retryAfter = null,
    ) {}

    /**
     * The problem of a JSON object. The status is the one of the response, which the status member only repeats;
     * a member of the wrong type counts as missing, and so does a violation without a property path or a message.
     *
     * @param array<array-key, mixed> $members
     * @param string|null             $retryAfter the header of the response, of which only the form in seconds is read
     */
    public static function fromMembers(int $status, array $members, ?string $retryAfter = null): self
    {
        $type = $members['type'] ?? null;
        $title = $members['title'] ?? null;
        $detail = $members['detail'] ?? null;
        $violations = [];
        foreach (is_array($members['violations'] ?? null) ? $members['violations'] : [] as $violation) {
            $propertyPath = is_array($violation) ? $violation['propertyPath'] ?? null : null;
            $message = is_array($violation) ? $violation['message'] ?? null : null;
            $code = is_array($violation) ? $violation['code'] ?? null : null;
            if (is_string($propertyPath) && is_string($message)) {
                $violations[] = new Violation($propertyPath, $message, is_string($code) ? $code : null);
            }
        }
        $extensions = [];
        foreach ($members as $name => $value) {
            if (!in_array($name, ['type', 'title', 'status', 'detail', 'violations'], true)) {
                $extensions[(string) $name] = $value;
            }
        }

        return new self(
            $status,
            is_string($type) && '' !== $type ? $type : self::DEFAULT_TYPE,
            is_string($title) ? $title : '',
            is_string($detail) ? $detail : null,
            $violations,
            $extensions,
            null !== $retryAfter && 1 === preg_match('/^[0-9]{1,9}$/D', $retryAfter) ? (int) $retryAfter : null,
        );
    }
}

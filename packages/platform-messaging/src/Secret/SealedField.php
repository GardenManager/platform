<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Secret;

use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * The field of a command that a sealed secret belongs to. A sealed box authenticates no associated data, so the secret
 * is enclosed together with its field.
 *
 * @internal
 */
final readonly class SealedField
{
    public function __construct(
        private string $type,
        private Ulid $aggregateId,
        private string $field,
    ) {}

    public function enclose(#[SensitiveParameter] string $secret): string
    {
        return $this->name() . $secret;
    }

    /**
     * The secret, or null when it was enclosed for another field.
     */
    public function disclose(#[SensitiveParameter] string $enclosed): ?string
    {
        $name = $this->name();

        return str_starts_with($enclosed, $name) ? substr($enclosed, strlen($name)) : null;
    }

    private function name(): string
    {
        return $this->type . "\n" . $this->aggregateId->toRfc4122() . "\n" . $this->field . "\n";
    }
}

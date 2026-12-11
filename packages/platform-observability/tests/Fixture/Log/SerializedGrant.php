<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Fixture\Log;

use JsonSerializable;
use stdClass;

/**
 * An object whose JSON form holds another object with credentials, which Monolog's normalizer does not normalize.
 */
final readonly class SerializedGrant implements JsonSerializable
{
    public function __construct(
        private string $accessToken,
    ) {}

    /**
     * @return array{id: int, grant: stdClass, self: self}
     */
    public function jsonSerialize(): array
    {
        $grant = new stdClass();
        $grant->access_token = $this->accessToken;
        $grant->raw = $this->accessToken;

        return ['id' => 1, 'grant' => $grant, 'self' => $this];
    }
}

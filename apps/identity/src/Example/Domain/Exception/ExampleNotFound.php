<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class ExampleNotFound extends ProblemException
{
    public static function inTenant(Ulid $tenantId, Ulid $id): self
    {
        return new self(sprintf('Example %s does not exist.', $id), ['tenant_id' => (string) $tenantId, 'example_id' => (string) $id]);
    }

    public function type(): string
    {
        return 'example-not-found';
    }

    public function title(): string
    {
        return 'Example not found';
    }

    public function status(): int
    {
        return 404;
    }
}

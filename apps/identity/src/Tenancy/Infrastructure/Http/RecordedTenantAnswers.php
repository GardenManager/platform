<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http;

use GardenManager\Identity\Tenancy\Application\TenantAnswers;
use GardenManager\Platform\Api\Idempotency\RecordedAnswers;
use Symfony\Component\Uid\Ulid;

/**
 * The answers that platform-api recorded with their idempotency keys.
 */
final readonly class RecordedTenantAnswers implements TenantAnswers
{
    public function __construct(
        private RecordedAnswers $answers,
    ) {}

    public function forgetOf(Ulid $tenantId): void
    {
        $this->answers->deleteOfTenant($tenantId);
    }

    public function forgetCreationOf(Ulid $tenantId): void
    {
        $this->answers->deleteAbout($tenantId);
    }
}

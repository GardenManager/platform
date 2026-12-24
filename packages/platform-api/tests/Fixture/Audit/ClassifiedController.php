<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Audit;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;

#[RouteAudit(AuditClassification::StandardRead, 'garden.plant')]
final readonly class ClassifiedController
{
    public function list(): void {}

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.owner', id: 'owner')]
    public function owner(): void {}

    #[RouteAudit(AuditClassification::Write)]
    public function water(): void {}
}

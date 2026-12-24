<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Unit\AuditLog\Domain\Enum;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuditKind::class)]
#[CoversClass(AuditAction::class)]
final class AuditKindTest extends TestCase
{
    public function testLoginsLogoutsAndSwitchesOfTheTenantAreNeitherChangesNorReads(): void
    {
        self::assertSame([AuditAction::Login, AuditAction::Logout, AuditAction::TenantSwitch], AuditKind::Authentication->actions());
        self::assertSame([AuditAction::SensitiveRead, AuditAction::Read], AuditKind::Read->actions());
        self::assertSame([AuditAction::Create, AuditAction::Update, AuditAction::Delete, AuditAction::AccessDenied, AuditAction::Grant, AuditAction::Revoke], AuditKind::Change->actions());
    }
}

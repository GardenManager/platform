<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Entity;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantStatusTransitionNotAllowed;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(Tenant::class)]
#[CoversClass(Organization::class)]
#[CoversClass(TenantStatusTransitionNotAllowed::class)]
final class TenantTest extends TestCase
{
    private const string PROVISIONED = '2026-12-13 09:00:00+00:00';
    private const string CHANGED = '2026-12-13 10:00:00+00:00';

    public function testANewTenantIsProvisioningInItsOrganization(): void
    {
        $organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::PROVISIONED));

        $tenant = Tenant::provision(Tenant::newId(), $organization, 'North plots', Uuid::v4(), new DateTimeImmutable(self::PROVISIONED));

        self::assertSame(TenantStatus::Provisioning, $tenant->status());
        self::assertTrue($organization->id()->equals($tenant->organizationId()));
        self::assertSame('North plots', $tenant->name());
        self::assertEquals(new DateTimeImmutable(self::PROVISIONED), $tenant->createdAt());
        self::assertEquals(new DateTimeImmutable(self::PROVISIONED), $tenant->updatedAt());
        self::assertFalse($tenant->tenantId()->equals(Tenant::newId()));
    }

    public function testRenamingChangesTheNameAndWhenTheTenantChanged(): void
    {
        $organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::PROVISIONED));
        $tenant = Tenants::active(Tenant::newId(), $organization, 'North plots', new DateTimeImmutable(self::PROVISIONED));

        $tenant->rename('North plots', new DateTimeImmutable(self::CHANGED));
        self::assertEquals(new DateTimeImmutable(self::PROVISIONED), $tenant->updatedAt());

        $tenant->rename('South plots', new DateTimeImmutable(self::CHANGED));
        self::assertSame('South plots', $tenant->name());
        self::assertSame(TenantStatus::Active, $tenant->status());
        self::assertEquals(new DateTimeImmutable(self::CHANGED), $tenant->updatedAt());
    }

    public function testTheRevisionGrowsWithTheNameAndTheVersionWithEverySuspensionAndResumption(): void
    {
        $now = new DateTimeImmutable(self::CHANGED);
        $tenant = Tenant::provision(Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', Uuid::v4(), $now);
        $tenant->activate($now);
        self::assertSame([1, 1], [$tenant->version(), $tenant->revision()]);
        $tenant->suspend($now);
        self::assertSame([2, 1], [$tenant->version(), $tenant->revision()]);
        $tenant->resume($now);
        self::assertSame([3, 1], [$tenant->version(), $tenant->revision()]);

        $tenant->rename('North plots', $now);
        self::assertSame([3, 1], [$tenant->version(), $tenant->revision()]);
        $tenant->rename('South plots', $now);
        self::assertSame([3, 2], [$tenant->version(), $tenant->revision()]);
    }

    public function testEachSuspensionAndResumptionIsARunOfItsOwnUntilItEnds(): void
    {
        $now = new DateTimeImmutable(self::CHANGED);
        $tenant = self::tenant(TenantStatus::Active);
        $provisioning = $tenant->workflowRun();
        self::assertNotNull($tenant->runEndedAt(), 'The activation ended the run of the provisioning.');
        self::assertFalse($tenant->takeOverRun());

        $tenant->suspend($now);
        $suspension = $tenant->workflowRun();
        self::assertSame([false, true, null], [$tenant->isInRun($provisioning), $tenant->isInRun($suspension), $tenant->runEndedAt()]);
        self::assertTrue($tenant->takeOverRun());
        self::assertFalse($tenant->isInRun($suspension));
        self::assertEquals($now, $tenant->runStartedAt(), 'The tenant waits since the first run began.');

        $tenant->endRun($now);
        self::assertFalse($tenant->takeOverRun());
        $tenant->resume($now);
        self::assertNull($tenant->runEndedAt());
        self::assertSame(3, $tenant->version(), 'Another run of the same suspension is no change of the tenant.');
    }

    #[TestWith([TenantStatus::Active, TenantStatus::Active])]
    #[TestWith([TenantStatus::Suspended, TenantStatus::Suspended])]
    #[TestWith([TenantStatus::Failed, TenantStatus::Failed])]
    #[TestWith([TenantStatus::Provisioning, TenantStatus::Failed])]
    public function testADeletionGivesTheStatusBackUntilThePointOfNoReturn(TenantStatus $before, TenantStatus $after): void
    {
        $now = new DateTimeImmutable(self::CHANGED);
        $tenant = self::tenant($before);
        if (TenantStatus::Suspended === $before) {
            $tenant->endRun($now);
        }
        self::assertFalse($tenant->cancelDeletion($now), 'A tenant that is not being deleted stays as it is.');
        $version = $tenant->version();

        $tenant->delete($now);
        $first = $tenant->workflowRun();
        $tenant->delete($now->modify('+1 hour'));
        self::assertFalse($tenant->isInRun($first), 'Another request replaces the run.');
        self::assertSame([$version + 1, null], [$tenant->version(), $tenant->runEndedAt()]);
        self::assertEquals($now, $tenant->runStartedAt());

        self::assertTrue($tenant->cancelDeletion($now));
        self::assertSame($after, $tenant->status());
        self::assertNotNull($tenant->runEndedAt());

        $tenant->delete($now);
        $tenant->commitDeletion();
        self::assertFalse($tenant->cancelDeletion($now));
        self::assertSame(TenantStatus::Deleting, $tenant->status());
        self::assertNull($tenant->runEndedAt());
    }

    #[TestWith(['suspend', TenantStatus::Suspended])]
    #[TestWith(['resume', TenantStatus::Active])]
    public function testUndoingADeletionStartsTheRunAgainThatItReplacedAtWork(string $change, TenantStatus $status): void
    {
        $now = new DateTimeImmutable(self::CHANGED);
        $tenant = self::tenant('suspend' === $change ? TenantStatus::Active : TenantStatus::Suspended);
        'suspend' === $change ? $tenant->suspend($now) : $tenant->resume($now);
        $tenant->delete($now);
        $tenant->delete($now);
        $deletion = $tenant->workflowRun();

        self::assertTrue($tenant->cancelDeletion($now->modify('+1 minute')));

        self::assertSame([$status, null], [$tenant->status(), $tenant->runEndedAt()]);
        self::assertFalse($tenant->isInRun($deletion));
        self::assertEquals($now->modify('+1 minute'), $tenant->runStartedAt());
        $tenant->endRun($now);
        $tenant->delete($now);
        self::assertTrue($tenant->cancelDeletion($now));
        self::assertNotNull($tenant->runEndedAt(), 'A settled tenant needs no other run.');
    }

    #[TestWith([TenantStatus::Provisioning])]
    #[TestWith([TenantStatus::Failed])]
    #[TestWith([TenantStatus::Deleting])]
    public function testOnlyASuspensionOrAResumptionIsTakenOver(TenantStatus $status): void
    {
        self::assertFalse(self::tenant($status)->takeOverRun());
    }

    public function testAPersonalOrganizationNamesItsPrincipal(): void
    {
        $principalId = Uuid::v4();

        $personal = Organization::personal(Organization::newId(), $principalId, 'Alice Example', new DateTimeImmutable(self::PROVISIONED));

        self::assertTrue($principalId->equals($personal->personalPrincipalId()));
        self::assertNull(Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::PROVISIONED))->personalPrincipalId());
    }

    /**
     * @return iterable<string, array{TenantStatus, string, TenantStatus}>
     */
    public static function allowedChanges(): iterable
    {
        yield 'provisioning is activated' => [TenantStatus::Provisioning, 'activate', TenantStatus::Active];
        yield 'provisioning fails' => [TenantStatus::Provisioning, 'failProvisioning', TenantStatus::Failed];
        yield 'failed is provisioned again' => [TenantStatus::Failed, 'restartProvisioning', TenantStatus::Provisioning];
        yield 'failed starts its deletion' => [TenantStatus::Failed, 'delete', TenantStatus::Deleting];
        yield 'provisioning starts its deletion' => [TenantStatus::Provisioning, 'delete', TenantStatus::Deleting];
        yield 'active is suspended' => [TenantStatus::Active, 'suspend', TenantStatus::Suspended];
        yield 'active starts its deletion' => [TenantStatus::Active, 'delete', TenantStatus::Deleting];
        yield 'suspended is resumed' => [TenantStatus::Suspended, 'resume', TenantStatus::Active];
        yield 'suspended starts its deletion' => [TenantStatus::Suspended, 'delete', TenantStatus::Deleting];
    }

    #[DataProvider('allowedChanges')]
    public function testAnAllowedChangeSetsTheStatusAndItsTime(TenantStatus $from, string $change, TenantStatus $to): void
    {
        $tenant = self::tenant($from);

        self::change($tenant, $change);

        self::assertSame($to, $tenant->status());
        self::assertEquals(new DateTimeImmutable(self::CHANGED), $tenant->updatedAt());
        self::assertEquals(new DateTimeImmutable(self::PROVISIONED), $tenant->createdAt());
    }

    /**
     * @return iterable<string, array{TenantStatus, string, TenantStatus}>
     */
    public static function forbiddenChanges(): iterable
    {
        yield 'provisioning is suspended' => [TenantStatus::Provisioning, 'suspend', TenantStatus::Suspended];
        yield 'provisioning is provisioned again' => [TenantStatus::Provisioning, 'restartProvisioning', TenantStatus::Provisioning];
        yield 'failed is activated' => [TenantStatus::Failed, 'activate', TenantStatus::Active];
        yield 'active fails' => [TenantStatus::Active, 'failProvisioning', TenantStatus::Failed];
        yield 'active is provisioned again' => [TenantStatus::Active, 'restartProvisioning', TenantStatus::Provisioning];
        yield 'active is activated' => [TenantStatus::Active, 'activate', TenantStatus::Active];
        yield 'suspended is activated' => [TenantStatus::Suspended, 'activate', TenantStatus::Active];
        yield 'active is resumed' => [TenantStatus::Active, 'resume', TenantStatus::Active];
        yield 'provisioning is resumed' => [TenantStatus::Provisioning, 'resume', TenantStatus::Active];
        yield 'suspended is suspended' => [TenantStatus::Suspended, 'suspend', TenantStatus::Suspended];
        yield 'deleting is activated' => [TenantStatus::Deleting, 'activate', TenantStatus::Active];
        yield 'deleting is suspended' => [TenantStatus::Deleting, 'suspend', TenantStatus::Suspended];
        yield 'deleting is resumed' => [TenantStatus::Deleting, 'resume', TenantStatus::Active];
    }

    #[DataProvider('forbiddenChanges')]
    public function testAForbiddenChangeIsAConflictAndChangesNothing(TenantStatus $from, string $change, TenantStatus $to): void
    {
        $tenant = self::tenant($from);

        try {
            self::change($tenant, $change);
            self::fail(sprintf('The tenant went from %s to %s.', $from->value, $to->value));
        } catch (TenantStatusTransitionNotAllowed $exception) {
            self::assertSame(['tenant-status-transition-not-allowed', 'Tenant status transition not allowed', 409], [$exception->type(), $exception->title(), $exception->status()]);
            self::assertSame(sprintf('Tenant %s cannot go from %s to %s.', $tenant->tenantId(), $from->value, $to->value), $exception->getMessage());
            self::assertSame(['tenant_id' => $tenant->tenantId()->toString(), 'from' => $from->value, 'to' => $to->value], $exception->context());
        }

        self::assertSame($from, $tenant->status());
        self::assertNotEquals(new DateTimeImmutable(self::CHANGED), $tenant->updatedAt());
    }

    private static function tenant(TenantStatus $status): Tenant
    {
        $at = new DateTimeImmutable(self::PROVISIONED);
        return Tenants::in($status, Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $at), 'North plots', Uuid::v4(), $at);
    }

    private static function change(Tenant $tenant, string $change): void
    {
        $at = new DateTimeImmutable(self::CHANGED);
        match ($change) {
            'activate' => $tenant->activate($at),
            'failProvisioning' => $tenant->failProvisioning($at),
            'restartProvisioning' => $tenant->restartProvisioning($at),
            'suspend' => $tenant->suspend($at),
            'resume' => $tenant->resume($at),
            'delete' => $tenant->delete($at),
            default => self::fail(sprintf('There is no change %s.', $change)),
        };
    }
}

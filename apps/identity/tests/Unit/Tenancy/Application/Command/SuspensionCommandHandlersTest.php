<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Application\Command\DeleteSuspendedAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteSuspendedAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\EndResumptionCommand;
use GardenManager\Identity\Tenancy\Application\Command\EndResumptionCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\EndSuspensionCommand;
use GardenManager\Identity\Tenancy\Application\Command\EndSuspensionCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\RestoreResumedAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\RestoreResumedAccessCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\ResumeTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\ResumeTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\SuspendTenantCommand;
use GardenManager\Identity\Tenancy\Application\Command\SuspendTenantCommandHandler;
use GardenManager\Identity\Tenancy\Application\TenantInRun;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantStatusTransitionNotAllowed;
use GardenManager\Identity\Tests\Fixture\Tenancy\InMemoryTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Tenancy\RecordedTenantSuspension;
use GardenManager\Identity\Tests\Fixture\Tenancy\Tenants;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

#[CoversClass(SuspendTenantCommandHandler::class)]
#[CoversClass(ResumeTenantCommandHandler::class)]
#[CoversClass(DeleteSuspendedAccessCommandHandler::class)]
#[CoversClass(EndSuspensionCommandHandler::class)]
#[CoversClass(RestoreResumedAccessCommandHandler::class)]
#[CoversClass(EndResumptionCommandHandler::class)]
#[CoversClass(TenantInRun::class)]
#[CoversClass(TenantNotInRun::class)]
final class SuspensionCommandHandlersTest extends TestCase
{
    private const string NOW = '2026-12-26 09:00:00+00:00';

    private InMemoryTenantRepository $tenants;
    private RecordedTenancyEvents $events;
    private RecordedTenancyAccess $access;
    private RecordedTenantSuspension $suspension;
    private Uuid $operator;

    protected function setUp(): void
    {
        $this->tenants = new InMemoryTenantRepository();
        $this->events = new RecordedTenancyEvents();
        $this->access = new RecordedTenancyAccess();
        $this->suspension = new RecordedTenantSuspension();
        $this->operator = Uuid::v4();
    }

    public function testASuspensionRefusesTheTenantAtOnceAndASecondRequestTakesOverTheRunThatDidNotEnd(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);

        $this->suspend($tenant->tenantId());
        $first = $tenant->workflowRun();
        self::assertSame(TenantStatus::Suspended, $tenant->status());
        $this->suspend($tenant->tenantId());

        self::assertSame(
            [['suspend', (string) $first, $this->operator->toRfc4122()], ['suspend', (string) $tenant->workflowRun(), $this->operator->toRfc4122()]],
            $this->suspension->recorded(),
        );
        self::assertFalse($tenant->isInRun($first));

        $this->end($tenant, $tenant->workflowRun());
        $this->suspend($tenant->tenantId());
        self::assertCount(2, $this->suspension->recorded(), 'A suspension that ended is not repeated.');
    }

    public function testAResumptionReplacesASuspensionThatIsStillAtWork(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);
        $this->suspend($tenant->tenantId());
        $suspension = $tenant->workflowRun();

        $this->resume($tenant->tenantId());

        self::assertSame(TenantStatus::Active, $tenant->status());
        foreach ([$this->deleteAccess(...), $this->end(...)] as $step) {
            try {
                $step($tenant, $suspension);
                self::fail('A step of the replaced suspension did its work.');
            } catch (TenantNotInRun) {
            }
        }
        self::assertSame([[], [], []], [$this->access->revoked(), $this->access->granted(), $this->events->recorded()]);

        $this->restoreAccess($tenant, $tenant->workflowRun());
        $this->endResumption($tenant, $tenant->workflowRun());
        self::assertSame(['tenant:' . $tenant->tenantId()], $this->access->granted());
        self::assertSame([['tenant.resumed', (string) $tenant->tenantId()]], $this->events->recorded());

        $this->resume($tenant->tenantId());
        self::assertCount(2, $this->suspension->recorded(), 'An active tenant is not resumed.');
    }

    public function testALateAttemptOfAStepAfterItsRunEndedDoesNothing(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);
        $this->suspend($tenant->tenantId());
        $run = $tenant->workflowRun();
        $this->deleteAccess($tenant, $run);
        $this->end($tenant, $run);
        self::assertSame([['tenant.suspended', (string) $tenant->tenantId()]], $this->events->recorded());

        $this->expectException(TenantNotInRun::class);
        $this->end($tenant, $run);
    }

    #[TestWith([TenantStatus::Provisioning])]
    #[TestWith([TenantStatus::Failed])]
    #[TestWith([TenantStatus::Deleting])]
    public function testATenantThatIsNeitherActiveNorSuspendedIsAConflict(TenantStatus $status): void
    {
        $tenant = $this->tenant($status);
        foreach ([$this->suspend(...), $this->resume(...)] as $change) {
            try {
                $change($tenant->tenantId());
                self::fail('The status changed.');
            } catch (TenantStatusTransitionNotAllowed) {
                self::assertSame($status, $tenant->status());
            }
        }
        self::assertSame([], $this->suspension->recorded());
    }

    public function testAnUnknownTenantIsNotFound(): void
    {
        $this->expectException(TenantNotFound::class);
        $this->suspend(new Ulid());
    }

    public function testAServiceSuspendsNoTenant(): void
    {
        $tenant = $this->tenant(TenantStatus::Active);

        $this->expectException(NotAUser::class);
        new SuspendTenantCommandHandler($this->tenants, $this->suspension, new MockClock(self::NOW))(new SuspendTenantCommand(Principal::service('audit'), Uuid::v4(), $tenant->tenantId()));
    }

    private function suspend(Ulid $tenantId): void
    {
        new SuspendTenantCommandHandler($this->tenants, $this->suspension, new MockClock(self::NOW))(new SuspendTenantCommand(Principal::user($this->operator), Uuid::v4(), $tenantId));
    }

    private function resume(Ulid $tenantId): void
    {
        new ResumeTenantCommandHandler($this->tenants, $this->suspension, new MockClock(self::NOW))(new ResumeTenantCommand(Principal::user($this->operator), Uuid::v4(), $tenantId));
    }

    private function deleteAccess(Tenant $tenant, Ulid $run): void
    {
        new DeleteSuspendedAccessCommandHandler(new TenantInRun($this->tenants), $this->access)(new DeleteSuspendedAccessCommand(Principal::service('identity'), $tenant->tenantId(), $run));
    }

    private function end(Tenant $tenant, Ulid $run): void
    {
        new EndSuspensionCommandHandler(new TenantInRun($this->tenants), $this->events, new MockClock(self::NOW))(new EndSuspensionCommand(Principal::service('identity'), $tenant->tenantId(), $run));
    }

    private function restoreAccess(Tenant $tenant, Ulid $run): void
    {
        new RestoreResumedAccessCommandHandler(new TenantInRun($this->tenants), $this->access)(new RestoreResumedAccessCommand(Principal::service('identity'), $tenant->tenantId(), $run));
    }

    private function endResumption(Tenant $tenant, Ulid $run): void
    {
        new EndResumptionCommandHandler(new TenantInRun($this->tenants), $this->events, new MockClock(self::NOW))(new EndResumptionCommand(Principal::service('identity'), $tenant->tenantId(), $run));
    }

    private function tenant(TenantStatus $status): Tenant
    {
        $now = new DateTimeImmutable(self::NOW);
        $tenant = Tenants::in($status, Tenant::newId(), Organization::create(Organization::newId(), 'Riverside Allotments', $now), 'North plots', Uuid::v4(), $now);
        $this->tenants->add($tenant);

        return $tenant;
    }
}

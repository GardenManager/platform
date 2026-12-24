<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration;

use GardenManager\Platform\Audit\Access\DeniedBy;
use GardenManager\Platform\Audit\Access\TenantObject;
use GardenManager\Platform\Audit\Access\Userset;
use GardenManager\Platform\Audit\AccessAuditEmitter;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The audit events of access in the outbox of a service on PostgreSQL: valid against their contracts, in the tenant
 * they name, with the principal of their command as the actor, and none of a command that rolled back.
 */
#[CoversClass(AccessAuditEmitter::class)]
#[CoversClass(Userset::class)]
final class AccessAuditEmitterTest extends KernelTestCase
{
    private Ulid $tenantId;
    private Principal $actor;
    private Principal $subject;

    protected function setUp(): void
    {
        Tables::create();
        $this->tenantId = new Ulid();
        $this->actor = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'alice'));
        $this->subject = Principal::user(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'bob'));
    }

    public function testAGrantAndARevocationAreEventsOfTheTenantWithTheirActorSubjectRelationAndObject(): void
    {
        $tenant = new ObjectReference('tenant', $this->tenantId);
        $this->inTenant(function () use ($tenant): void {
            $this->emitter()->granted($this->tenantId, $this->subject, 'owner', $tenant);
            $this->emitter()->revoked($this->tenantId, $this->subject, 'owner', $tenant);
        });

        $events = Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED);
        self::assertCount(2, $events);
        foreach ([['grant', $events[0]], ['revoke', $events[1]]] as [$change, $row]) {
            $event = $row['event'];
            self::assertSame($this->tenantId->toRfc4122(), $row['tenant_id']);
            self::assertSame($this->tenantId->toBase32(), $event->tenant);
            self::assertSame((string) $this->actor, $event->actor);
            self::assertSame('urn:gm:audit', $event->source);
            self::assertEquals((object) [
                'change' => $change,
                'subject' => (string) $this->subject,
                'relation' => 'owner',
                'object' => 'tenant:' . $this->tenantId->toBase32(),
            ], $event->data);
            new EventContract(self::contracts(), AccessAuditEmitter::PERMISSION_CHANGED)->assertProduced($event);
        }
        self::assertNotSame($events[0]['event']->subject, $events[1]['event']->subject, 'Each audit event is an aggregate of its own.');
    }

    public function testTheUsersOfARoleGainAndLoseAPermissionAsAUsersetOfTheAuthorizationModel(): void
    {
        $role = new Ulid();
        $assignees = new Userset('role', $this->tenantId, $role, 'assignee');
        $this->inTenant(function () use ($assignees): void {
            $this->emitter()->granted($this->tenantId, $assignees, 'can_manage_roles', new ObjectReference('tenant', $this->tenantId));
            $this->emitter()->revoked($this->tenantId, $assignees, 'can_manage_roles', new ObjectReference('tenant', $this->tenantId));
        });

        $events = Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED);
        self::assertCount(2, $events);
        foreach ([['grant', $events[0]], ['revoke', $events[1]]] as [$change, $row]) {
            self::assertEquals((object) [
                'change' => $change,
                'subject' => sprintf('role:%s/%s#assignee', $this->tenantId->toBase32(), $role->toBase32()),
                'relation' => 'can_manage_roles',
                'object' => 'tenant:' . $this->tenantId->toBase32(),
            ], $row['event']->data);
            new EventContract(self::contracts(), AccessAuditEmitter::PERMISSION_CHANGED)->assertProduced($row['event']);
        }
    }

    public function testAUserGainsAndLosesARelationOnAnObjectThatItsTenantScopes(): void
    {
        $group = new Ulid();
        $object = new TenantObject('group', $this->tenantId, $group);
        $this->inTenant(function () use ($object): void {
            $this->emitter()->granted($this->tenantId, $this->subject, 'member', $object);
            $this->emitter()->revoked($this->tenantId, $this->subject, 'member', $object);
        });

        $events = Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED);
        self::assertCount(2, $events);
        foreach ([['grant', $events[0]], ['revoke', $events[1]]] as [$change, $row]) {
            self::assertEquals((object) [
                'change' => $change,
                'subject' => (string) $this->subject,
                'relation' => 'member',
                'object' => sprintf('group:%s/%s', $this->tenantId->toBase32(), $group->toBase32()),
            ], $row['event']->data);
            new EventContract(self::contracts(), AccessAuditEmitter::PERMISSION_CHANGED)->assertProduced($row['event']);
        }
    }

    public function testAnObjectOfAnotherTenantOrOfNoTypeOfTheModelIsRefused(): void
    {
        $refused = null;
        $this->inTenant(function () use (&$refused): void {
            try {
                $this->emitter()->granted($this->tenantId, $this->subject, 'member', new TenantObject('group', new Ulid(), new Ulid()));
            } catch (InvalidArgumentException $refusal) {
                $refused = $refusal->getMessage();
            }
        });
        self::assertIsString($refused);
        self::assertStringContainsString('belongs to another tenant than', $refused);
        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED));

        $this->expectException(InvalidArgumentException::class);
        new TenantObject('Group', $this->tenantId, new Ulid());
    }

    public function testAUsersetNamesATypeAndARelationOfTheModel(): void
    {
        foreach ([['Role', 'assignee'], ['role', 'assignee#'], ['', 'assignee'], ['role', '']] as [$type, $relation]) {
            try {
                new Userset($type, new Ulid(), new Ulid(), $relation);
                self::fail(sprintf('"%s" and "%s" were taken.', $type, $relation));
            } catch (InvalidArgumentException $refusal) {
                self::assertStringEndsWith('is no type or relation of the authorization model.', $refusal->getMessage());
            }
        }
    }

    public function testADenialIsAnEventOfTheTenantWithItsDeniedPrincipalPermissionObjectAndRoute(): void
    {
        $this->inTenant(function (): void {
            $this->emitter()->denied($this->tenantId, 'can_manage_tenant', new ObjectReference('tenant', $this->tenantId), DeniedBy::Permission, 'tenant_rename', 'GardenManager\Identity\Tenancy\Application\Command\RenameTenantCommand');
            $this->emitter()->denied($this->tenantId, 'can_view_tenant', new ObjectReference('tenant', $this->tenantId), DeniedBy::MembershipGate, 'tenant_show');
        });

        $events = Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED);
        self::assertCount(2, $events);
        self::assertEquals((object) [
            'permission' => 'can_manage_tenant',
            'object' => 'tenant:' . $this->tenantId->toBase32(),
            'deniedBy' => 'permission',
            'route' => 'tenant_rename',
            'messageClass' => 'GardenManager\Identity\Tenancy\Application\Command\RenameTenantCommand',
        ], $events[0]['event']->data);
        self::assertEquals((object) [
            'permission' => 'can_view_tenant',
            'object' => 'tenant:' . $this->tenantId->toBase32(),
            'deniedBy' => 'membership-gate',
            'route' => 'tenant_show',
        ], $events[1]['event']->data);
        foreach ($events as $row) {
            self::assertSame((string) $this->actor, $row['event']->actor);
            self::assertSame($this->tenantId->toRfc4122(), $row['tenant_id']);
            new EventContract(self::contracts(), AccessAuditEmitter::ACCESS_DENIED)->assertProduced($row['event']);
        }
    }

    public function testOutsideEveryTenantAGrantARevocationAndADenialAreEventsOfTheCell(): void
    {
        $organization = new ObjectReference('organization', new Ulid());
        $cell = new ObjectReference('cell', Uuid::v4());
        $this->inCommand(function () use ($organization, $cell): void {
            $this->emitter()->granted(null, $this->subject, 'operator', $cell);
            $this->emitter()->revoked(null, $this->subject, 'admin', $organization);
            $this->emitter()->denied(null, 'can_view_audit_log', $cell, DeniedBy::Permission, 'cell_audit_entries', 'App\ListCellAuditEntriesQuery');
        }, null);

        $changes = Tables::outboxEvents(AccessAuditEmitter::CELL_PERMISSION_CHANGED);
        $denials = Tables::outboxEvents(AccessAuditEmitter::CELL_ACCESS_DENIED);
        self::assertEquals([
            (object) ['change' => 'grant', 'subject' => (string) $this->subject, 'relation' => 'operator', 'object' => 'cell:' . $cell->id->toRfc4122()],
            (object) ['change' => 'revoke', 'subject' => (string) $this->subject, 'relation' => 'admin', 'object' => 'organization:' . $organization->id->toBase32()],
        ], array_map(static fn(array $row): mixed => $row['event']->data, $changes));
        self::assertEquals([(object) [
            'permission' => 'can_view_audit_log',
            'object' => 'cell:' . $cell->id->toRfc4122(),
            'deniedBy' => 'permission',
            'route' => 'cell_audit_entries',
            'messageClass' => 'App\ListCellAuditEntriesQuery',
        ]], array_map(static fn(array $row): mixed => $row['event']->data, $denials));
        foreach ([...$changes, ...$denials] as ['tenant_id' => $tenant, 'event' => $event]) {
            self::assertNull($tenant);
            self::assertObjectNotHasProperty('tenant', $event);
            self::assertSame((string) $this->actor, $event->actor);
            self::assertIsString($event->type);
            new EventContract(self::contracts(), $event->type)->assertProduced($event);
        }
    }

    public function testNothingThatATenantScopesIsAFactOfTheCell(): void
    {
        foreach ([
            fn() => $this->emitter()->granted(null, new Userset('role', $this->tenantId, new Ulid(), 'assignee'), 'admin', new ObjectReference('organization', new Ulid())),
            fn() => $this->emitter()->granted(null, $this->subject, 'member', new TenantObject('group', $this->tenantId, new Ulid())),
        ] as $emit) {
            try {
                $this->inCommand($emit, null);
                self::fail('The emitter took an object of a tenant.');
            } catch (InvalidArgumentException $refusal) {
                self::assertStringEndsWith('belongs to another tenant than the cell, which has none.', $refusal->getMessage());
            }
        }
        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::CELL_PERMISSION_CHANGED));
    }

    public function testAChangeOfACommandThatRollsBackLeavesNoEvent(): void
    {
        try {
            $this->inTenant(function (): void {
                $this->emitter()->granted($this->tenantId, $this->subject, 'owner', new ObjectReference('tenant', $this->tenantId));

                throw new RuntimeException('The command fails after its grant.');
            });
            self::fail('The command did not fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('The command fails after its grant.', $failure->getMessage());
        }

        self::assertSame([], Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED));
    }

    public function testRefusesWhatNoAuditEventOfAccessHolds(): void
    {
        $tenant = new ObjectReference('tenant', $this->tenantId);
        $refusals = [
            'a service as the subject' => [fn() => $this->emitter()->granted($this->tenantId, Principal::service('identity'), 'owner', $tenant), 'Only a user, or the users of a role or group, gains or loses a permission, not service:identity.'],
            'the users of a role of another tenant' => [fn() => $this->emitter()->granted($this->tenantId, new Userset('role', new Ulid(), new Ulid(), 'assignee'), 'can_manage_roles', $tenant), 'belongs to another tenant than'],
            'a relation of another form' => [fn() => $this->emitter()->revoked($this->tenantId, $this->subject, 'Owner', $tenant), '"Owner" is no relation of the authorization model.'],
            'an object without a ULID' => [fn() => $this->emitter()->granted($this->tenantId, $this->subject, 'owner', new ObjectReference('tenant', Uuid::v4())), 'has no ULID, which an audit event of access needs.'],
            'a denial of a message without its class' => [fn() => $this->emitter()->denied($this->tenantId, 'can_manage_tenant', $tenant, DeniedBy::Permission, 'tenant_rename'), 'A denial names the class of its message exactly when the permission of a message denied it.'],
            'a denial of the gate with a class' => [fn() => $this->emitter()->denied($this->tenantId, 'can_view_tenant', $tenant, DeniedBy::MembershipGate, 'tenant_show', 'App\ShowTenantQuery'), 'A denial names the class of its message exactly when the permission of a message denied it.'],
            'a denial without its route' => [fn() => $this->emitter()->denied($this->tenantId, 'can_view_tenant', $tenant, DeniedBy::Voter, ''), 'A denied request names its route, of at most 255 bytes.'],
            'a class of another form' => [fn() => $this->emitter()->denied($this->tenantId, 'can_manage_tenant', $tenant, DeniedBy::Permission, 'tenant_rename', 'App/RenameTenant'), '"App/RenameTenant" is no class name of at most 255 bytes.'],
        ];
        foreach ($refusals as $what => [$emit, $message]) {
            try {
                $this->inTenant($emit);
                self::fail(sprintf('The emitter took %s.', $what));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage(), $what);
            }
        }
        self::assertSame([], [...Tables::outboxEvents(AccessAuditEmitter::PERMISSION_CHANGED), ...Tables::outboxEvents(AccessAuditEmitter::ACCESS_DENIED)]);
    }

    /**
     * @param callable(): mixed $work
     */
    private function inTenant(callable $work): void
    {
        $this->inCommand($work, $this->tenantId);
    }

    /**
     * Runs $work in the scope of a command of the actor, in a transaction of $tenant, or for null outside every tenant.
     *
     * @param callable(): mixed $work
     */
    private function inCommand(callable $work, ?Ulid $tenant): void
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            $transaction->run(fn() => CommandFlush::run(self::getContainer(), static function () use ($work): void {
                $work();
            }, $this->actor));
        } finally {
            $context->reset();
        }
    }

    private function emitter(): AccessAuditEmitter
    {
        $emitter = self::getContainer()->get(AccessAuditEmitter::class);

        return $emitter instanceof AccessAuditEmitter ? $emitter : throw new LogicException('The kernel has no AccessAuditEmitter.');
    }

    private static function contracts(): string
    {
        return dirname(__DIR__, 4) . '/contracts/events';
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}

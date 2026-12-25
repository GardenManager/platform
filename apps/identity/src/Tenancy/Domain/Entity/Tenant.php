<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantStatusTransitionNotAllowed;
use GardenManager\Platform\Audit\Attribute as Audit;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The isolation boundary of tenant data, owned by an organization. Its row is tenant data itself: row-level security
 * shows it only inside its own tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tenant')]
#[ORM\Index(name: 'tenant_founder', columns: ['founder_id'])]
#[Audit\Audited('identity.tenant')]
final class Tenant
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'ulid')]
        private Ulid $tenantId,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Organization $organization,
        #[ORM\Column(type: Types::STRING, length: 255)]
        #[Audit\Mask]
        private string $name,
        #[ORM\Column(type: 'uuid')]
        private Uuid $founderId,
        #[ORM\Column(type: Types::STRING, length: 16, enumType: TenantStatus::class)]
        private TenantStatus $status,
        #[ORM\Column(type: 'ulid')]
        private Ulid $workflowRun,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $runStartedAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        #[Audit\Exclude]
        private ?DateTimeImmutable $runEndedAt,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true, enumType: TenantStatus::class)]
        #[Audit\Exclude]
        private ?TenantStatus $deletingFrom,
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
        #[Audit\Exclude]
        private bool $replacedRunAtWork,
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
        #[Audit\Exclude]
        private bool $everActive,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
        #[Audit\Exclude]
        private int $version,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
        #[Audit\Exclude]
        private int $revision,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        #[Audit\Exclude]
        private DateTimeImmutable $updatedAt,
    ) {}

    public static function newId(): Ulid
    {
        return new Ulid();
    }

    /**
     * A tenant that its provisioning still has to give an owner, the founder, and the default roles.
     */
    public static function provision(Ulid $tenantId, Organization $organization, string $name, Uuid $founderId, DateTimeImmutable $now): self
    {
        return new self($tenantId, $organization, $name, $founderId, TenantStatus::Provisioning, new Ulid(), $now, null, null, false, false, 1, 1, $now, $now);
    }

    /**
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning
     */
    public function failProvisioning(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Failed, $now);
        $this->runEndedAt = $now;
    }

    /**
     * Provisions the tenant in another run.
     *
     * @throws TenantStatusTransitionNotAllowed unless the provisioning failed
     */
    public function restartProvisioning(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Provisioning, $now);
        $this->startRun($now);
    }

    /**
     * Provisions the tenant in another run in place of the one it is in, whose steps are refused from then on. The time
     * since when the tenant waits stays.
     *
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning
     */
    public function takeOverProvisioning(): void
    {
        if (TenantStatus::Provisioning !== $this->status) {
            throw TenantStatusTransitionNotAllowed::of($this->tenantId, $this->status, TenantStatus::Provisioning);
        }
        $this->workflowRun = new Ulid();
    }

    /**
     * Ends the provisioning.
     *
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning
     */
    public function activate(DateTimeImmutable $now): void
    {
        if (TenantStatus::Provisioning !== $this->status) {
            throw TenantStatusTransitionNotAllowed::of($this->tenantId, $this->status, TenantStatus::Active);
        }
        $this->transitionTo(TenantStatus::Active, $now);
        $this->everActive = true;
        $this->runEndedAt = $now;
    }

    /**
     * Refuses the tenant to its users at once; a run then takes their access away. It replaces a run that is still giving
     * the access back.
     *
     * @throws TenantStatusTransitionNotAllowed unless the tenant is active
     */
    public function suspend(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Suspended, $now);
        ++$this->version;
        $this->startRun($now);
    }

    /**
     * Makes a suspended tenant active; a run then gives its users their access back. It replaces a run that is still
     * taking the access away.
     *
     * @throws TenantStatusTransitionNotAllowed unless the tenant is suspended
     */
    public function resume(DateTimeImmutable $now): void
    {
        if (TenantStatus::Suspended !== $this->status) {
            throw TenantStatusTransitionNotAllowed::of($this->tenantId, $this->status, TenantStatus::Active);
        }
        $this->transitionTo(TenantStatus::Active, $now);
        ++$this->version;
        $this->startRun($now);
    }

    /**
     * Continues a suspension or a resumption in another run in place of the one that was lost, whose steps are refused
     * from then on. The time since when the tenant waits stays.
     *
     * @return bool false when no such run is at work on the tenant
     */
    public function takeOverRun(): bool
    {
        if (null !== $this->runEndedAt || !in_array($this->status, [TenantStatus::Active, TenantStatus::Suspended], true)) {
            return false;
        }
        $this->workflowRun = new Ulid();

        return true;
    }

    /**
     * Ends the run that suspended or resumed the tenant, whose steps are refused from then on.
     */
    public function endRun(DateTimeImmutable $now): void
    {
        $this->runEndedAt = $now;
    }

    /**
     * Refuses the tenant to its users at once; a run then removes it. A tenant that is being deleted already gets another
     * run in the place of the one that did not end, whose steps are refused from then on.
     */
    public function delete(DateTimeImmutable $now): void
    {
        if (TenantStatus::Deleting === $this->status) {
            $this->workflowRun = new Ulid();

            return;
        }
        // Its provisioning ends here, so it could only be started again.
        $this->deletingFrom = TenantStatus::Provisioning === $this->status ? TenantStatus::Failed : $this->status;
        $this->replacedRunAtWork = null === $this->runEndedAt;
        $this->transitionTo(TenantStatus::Deleting, $now);
        ++$this->version;
        $this->startRun($now);
    }

    /**
     * Passes the point of no return of the deletion, before the first data goes.
     */
    public function commitDeletion(): void
    {
        $this->deletingFrom = null;
    }

    /**
     * Gives the tenant the status back that it had before its deletion. It ends the run, or starts another one when the
     * deletion replaced a run that was still suspending or resuming the tenant, whose work is left to do.
     *
     * @return bool false once the deletion passed the point of no return, which changes nothing
     */
    public function cancelDeletion(DateTimeImmutable $now): bool
    {
        if (TenantStatus::Deleting !== $this->status || null === $this->deletingFrom) {
            return false;
        }
        $this->status = $this->deletingFrom;
        $this->deletingFrom = null;
        $this->updatedAt = $now;
        if ($this->replacedRunAtWork && TenantStatus::Failed !== $this->status) {
            $this->startRun($now);
        } else {
            $this->runEndedAt = $now;
        }

        return true;
    }

    /**
     * Whether the tenant was active once, so that other services know of it.
     */
    public function wasEverActive(): bool
    {
        return $this->everActive;
    }

    /**
     * Whether $run is the run of the workflow that works on the tenant, or was the last to.
     */
    public function isInRun(Ulid $run): bool
    {
        return $this->workflowRun->equals($run);
    }

    /**
     * The id of the current run of the workflow that provisions, suspends, resumes or deletes the tenant, or of the last
     * one.
     */
    public function workflowRun(): Ulid
    {
        return $this->workflowRun;
    }

    /**
     * Since when a workflow is or was at work on the tenant, whichever run took it over.
     */
    public function runStartedAt(): DateTimeImmutable
    {
        return $this->runStartedAt;
    }

    /**
     * When the current run ended, or null while it is at work.
     */
    public function runEndedAt(): ?DateTimeImmutable
    {
        return $this->runEndedAt;
    }

    public function rename(string $name, DateTimeImmutable $now): void
    {
        if ($name === $this->name) {
            return;
        }
        $this->name = $name;
        ++$this->revision;
        $this->updatedAt = $now;
    }

    public function tenantId(): Ulid
    {
        return $this->tenantId;
    }

    public function organizationId(): Ulid
    {
        return $this->organization->id();
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The principal id of the user who asked for the tenant and becomes its first owner.
     */
    public function founderId(): Uuid
    {
        return $this->founderId;
    }

    public function status(): TenantStatus
    {
        return $this->status;
    }

    /**
     * The version of the events of the tenant, from 1 for its creation; it grows with every suspension, resumption and
     * deletion.
     */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * Grows with every change of the name, from 1, and not with the status, which no PATCH changes.
     */
    public function revision(): int
    {
        return $this->revision;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * When the name or the status last changed.
     */
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function startRun(DateTimeImmutable $now): void
    {
        $this->workflowRun = new Ulid();
        $this->runStartedAt = $now;
        $this->runEndedAt = null;
    }

    private function transitionTo(TenantStatus $target, DateTimeImmutable $now): void
    {
        if (!$this->status->canTransitionTo($target)) {
            throw TenantStatusTransitionNotAllowed::of($this->tenantId, $this->status, $target);
        }
        $this->status = $target;
        $this->updatedAt = $now;
    }
}

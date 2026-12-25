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
        #[Audit\Exclude]
        private Ulid $provisioningRun,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
        #[Audit\Exclude]
        private int $version,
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
        return new self($tenantId, $organization, $name, $founderId, TenantStatus::Provisioning, new Ulid(), 1, $now, $now);
    }

    /**
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning
     */
    public function failProvisioning(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Failed, $now);
    }

    /**
     * Provisions the tenant in another run.
     *
     * @throws TenantStatusTransitionNotAllowed unless the provisioning failed
     */
    public function restartProvisioning(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Provisioning, $now);
        $this->provisioningRun = new Ulid();
    }

    /**
     * Provisions the tenant in another run in place of the one it is in, whose steps are refused from then on.
     *
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning
     */
    public function takeOverProvisioning(DateTimeImmutable $now): void
    {
        if (TenantStatus::Provisioning !== $this->status) {
            throw TenantStatusTransitionNotAllowed::of($this->tenantId, $this->status, TenantStatus::Provisioning);
        }
        $this->provisioningRun = new Ulid();
        $this->updatedAt = $now;
    }

    /**
     * Whether $run is the run that provisions the tenant or was the last to.
     */
    public function isProvisionedBy(Ulid $run): bool
    {
        return $this->provisioningRun->equals($run);
    }

    /**
     * The id of the current run of the provisioning, or of the last one.
     */
    public function provisioningRun(): Ulid
    {
        return $this->provisioningRun;
    }

    /**
     * @throws TenantStatusTransitionNotAllowed unless the tenant is provisioning or suspended
     */
    public function activate(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Active, $now);
    }

    /**
     * @throws TenantStatusTransitionNotAllowed unless the tenant is active
     */
    public function suspend(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Suspended, $now);
    }

    /**
     * @throws TenantStatusTransitionNotAllowed when the tenant is already being deleted
     */
    public function startDeletion(DateTimeImmutable $now): void
    {
        $this->transitionTo(TenantStatus::Deleting, $now);
    }

    public function rename(string $name, DateTimeImmutable $now): void
    {
        if ($name === $this->name) {
            return;
        }
        $this->name = $name;
        ++$this->version;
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
     * Grows with every change of the name, from 1, and not with the status, which no PATCH changes.
     */
    public function version(): int
    {
        return $this->version;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * When the name or the status last changed, or the tenant was provisioned.
     */
    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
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

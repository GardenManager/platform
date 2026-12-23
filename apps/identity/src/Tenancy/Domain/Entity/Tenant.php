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

/**
 * The isolation boundary of tenant data, owned by an organization. Its row is tenant data itself: row-level security
 * shows it only inside its own tenant.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tenant')]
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
        #[ORM\Column(type: Types::STRING, length: 16, enumType: TenantStatus::class)]
        private TenantStatus $status,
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

    public static function provision(Ulid $tenantId, Organization $organization, string $name, DateTimeImmutable $now): self
    {
        return new self($tenantId, $organization, $name, TenantStatus::Provisioning, 1, $now, $now);
    }

    /**
     * A tenant whose provisioning has no step of its own: provisioned and active at once.
     */
    public static function provisionActive(Ulid $tenantId, Organization $organization, string $name, DateTimeImmutable $now): self
    {
        $tenant = self::provision($tenantId, $organization, $name, $now);
        $tenant->activate($now);

        return $tenant;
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
        $this->touch($now);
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

    public function status(): TenantStatus
    {
        return $this->status;
    }

    /**
     * Grows with every change of the name or the status, from 1.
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
        $this->touch($now);
    }

    private function touch(DateTimeImmutable $now): void
    {
        ++$this->version;
        $this->updatedAt = $now;
    }
}

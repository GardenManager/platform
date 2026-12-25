<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineOrganizationRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\DoctrineTenantRepository;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Each test runs in a transaction of a new tenant that it rolls back.
 */
#[CoversClass(DoctrineTenantRepository::class)]
#[CoversClass(DoctrineOrganizationRepository::class)]
final class DoctrineTenantRepositoryTest extends KernelTestCase
{
    private const string NOW = '2026-12-13 09:00:00+00:00';

    private Ulid $tenantId;
    private Uuid $founder;

    protected function setUp(): void
    {
        $this->tenantId = Tenant::newId();
        $this->founder = Uuid::v4();
        StoredTenants::storeUser(self::getContainer(), $this->founder);
        $this->context()->enter($this->tenantId);
        $this->transaction()->begin();
    }

    protected function tearDown(): void
    {
        $this->transaction()->rollBack();
        $this->context()->reset();
        parent::tearDown();
    }

    public function testATenantAndItsOrganizationAreStoredAndFoundAgain(): void
    {
        $organization = $this->organization();
        $this->tenants()->add(Tenant::provision($this->tenantId, $organization, 'North plots', $this->founder, new DateTimeImmutable(self::NOW)));
        $this->flushAndClear();

        $tenant = $this->tenants()->find($this->tenantId);
        $found = $this->organizations()->find($organization->id());

        self::assertNotNull($tenant);
        self::assertTrue($this->tenantId->equals($tenant->tenantId()));
        self::assertTrue($organization->id()->equals($tenant->organizationId()));
        self::assertSame(['North plots', TenantStatus::Provisioning], [$tenant->name(), $tenant->status()]);
        self::assertTrue($this->founder->equals($tenant->founderId()));
        self::assertEquals(new DateTimeImmutable(self::NOW), $tenant->createdAt());
        self::assertNotNull($found);
        self::assertSame('Riverside Allotments', $found->name());
        self::assertEquals(new DateTimeImmutable(self::NOW), $found->createdAt());
    }

    public function testAChangedStatusIsStored(): void
    {
        $organization = $this->organization();
        $tenant = Tenant::provision($this->tenantId, $organization, 'North plots', $this->founder, new DateTimeImmutable(self::NOW));
        $this->tenants()->add($tenant);
        $tenant->activate(new DateTimeImmutable(self::NOW));
        $this->flushAndClear();

        $stored = $this->tenants()->find($this->tenantId);
        self::assertNotNull($stored);
        $stored->suspend(new DateTimeImmutable('2026-12-14 09:00:00+00:00'));
        $this->flushAndClear();

        $suspended = $this->tenants()->find($this->tenantId);
        self::assertNotNull($suspended);
        self::assertSame(TenantStatus::Suspended, $suspended->status());
        self::assertEquals(new DateTimeImmutable('2026-12-14 09:00:00+00:00'), $suspended->updatedAt());
    }

    public function testAnUnknownIdAndTheTenantOfAnotherTransactionAreNotFound(): void
    {
        $context = $this->context();
        $this->transaction()->rollBack();
        $context->reset();
        $other = StoredTenants::create(self::getContainer());
        $context->enter($this->tenantId);
        $this->transaction()->begin();

        self::assertNull($this->tenants()->find(new Ulid()));
        self::assertNull($this->tenants()->find($other));
        self::assertNull($this->organizations()->find(new Ulid()));
    }

    /**
     * An organization of the cell, committed outside the tenant, managed inside its transaction.
     */
    private function organization(): Organization
    {
        $this->transaction()->rollBack();
        $this->context()->reset();
        $organization = Organization::create(Organization::newId(), 'Riverside Allotments', new DateTimeImmutable(self::NOW));
        $this->transaction()->run(fn() => CommandFlush::run(self::getContainer(), fn() => $this->organizations()->add($organization)));
        $this->context()->enter($this->tenantId);
        $this->transaction()->begin();

        return $organization;
    }

    private function flushAndClear(): void
    {
        CommandFlush::run(self::getContainer());
        $this->entityManager()->clear();
    }

    private function tenants(): DoctrineTenantRepository
    {
        return new DoctrineTenantRepository($this->entityManager());
    }

    private function organizations(): DoctrineOrganizationRepository
    {
        return new DoctrineOrganizationRepository($this->entityManager(), $this->audit());
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function context(): TenantContext
    {
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);

        return $context;
    }

    private function transaction(): TenantTransaction
    {
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return $transaction;
    }

    private function audit(): EntityAudit
    {
        $audit = self::getContainer()->get(EntityAudit::class);
        self::assertInstanceOf(EntityAudit::class, $audit);

        return $audit;
    }
}

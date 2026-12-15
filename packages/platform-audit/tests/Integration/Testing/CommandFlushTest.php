<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration\Testing;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Audit\Testing\ScopeOfATest;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Bed;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\BedStatus;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(CommandFlush::class)]
#[CoversClass(ScopeOfATest::class)]
final class CommandFlushTest extends KernelTestCase
{
    public function testFlushesTheChangesOfATestAsTheCommandOfItsPrincipalWouldUnderASpanOfItsOwn(): void
    {
        Tables::create();
        $tenantId = new Ulid();
        $gardenId = new Ulid();
        $system = Tables::system();
        $system->insert('audit_garden', ['id' => $gardenId->toRfc4122(), 'name' => 'Riverside']);
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $context->enter($tenantId);
        $transaction->begin();
        CommandFlush::run(self::getContainer(), static function () use ($entityManager, $tenantId, $gardenId): void {
            $entityManager->persist(new Bed($tenantId, new Ulid(), ($entityManager->getReference(Garden::class, $gardenId) ?? throw new LogicException('No such garden.')), 'North bed', BedStatus::Planted, new DateTimeImmutable()));
        }, Principal::service('fixtures'));
        $transaction->commit();
        $context->reset();

        $payload = $system->createQueryBuilder()->select('payload')->from('outbox')->executeQuery()->fetchOne();
        $system->close();
        self::assertIsString($payload);
        $event = json_decode($payload, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $event);
        self::assertSame('service:fixtures', $event->actor);
        self::assertSame('00-' . CommandFlush::TRACE . '-' . CommandFlush::SPAN . '-01', $event->traceparent);
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}

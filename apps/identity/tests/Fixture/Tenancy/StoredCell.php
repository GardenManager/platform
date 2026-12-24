<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The bootstrap of the cell of the tests, redeemed by a user that has a record, without a tuple of OpenFGA. A test that
 * stores it removes it, as the cell has one.
 */
final class StoredCell
{
    /**
     * @return Uuid the namespace of the cell
     */
    public static function redeemedBy(ContainerInterface $container, Uuid $operator): Uuid
    {
        $namespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        Assert::assertIsString($namespace);
        Assert::assertInstanceOf(TenantContext::class, $context);
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $cellId = Uuid::fromString($namespace);
        $now = new DateTimeImmutable();
        $hash = hash('sha256', 'token');
        $cell = CellBootstrap::issue($cellId, $hash, $now);
        $cell->redeem($cellId, $hash, $operator, $now);
        $context->reset();
        $transaction->run(static fn() => CommandFlush::run($container, static fn() => $entityManager->persist($cell)));
        $entityManager->clear();

        return $cellId;
    }

    /**
     * Removes the bootstrap and the events it left in the outbox.
     */
    public static function remove(): void
    {
        $url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
        Assert::assertIsString($url);
        $owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        try {
            $owner->executeStatement('TRUNCATE cell_bootstrap');
            $owner->executeStatement("DELETE FROM outbox WHERE payload->>'type' = 'identity.cell-operator.granted.v1' OR payload#>>'{data,resourceType}' = 'identity.cell-bootstrap' OR payload#>>'{data,relation}' = 'operator'");
        } finally {
            $owner->close();
        }
    }
}

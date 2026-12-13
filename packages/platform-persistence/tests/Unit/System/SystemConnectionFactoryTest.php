<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit\System;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use GardenManager\Platform\Persistence\System\SystemConnectionFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SystemConnectionFactory::class)]
final class SystemConnectionFactoryTest extends TestCase
{
    public function testTheUrlMakesASystemConnectionWithoutConnecting(): void
    {
        $connection = SystemConnectionFactory::create('postgresql://service_system:secret@postgres:5432/service?serverVersion=19.0&charset=utf8');

        self::assertInstanceOf(PostgreSQLPlatform::class, $connection->getDatabasePlatform());
        self::assertFalse($connection->isConnected());
    }

    public function testAnEmptyUrlIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The URL of the system connection is empty.');

        SystemConnectionFactory::create('');
    }
}

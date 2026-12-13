<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use GardenManager\Platform\Persistence\TransactionSetting;
use SensitiveParameter;

/**
 * It implements the interface for the reason TenantTransactionConnection gives.
 */
final readonly class TenantTransactionDriver implements Driver
{
    /**
     * @param iterable<TransactionSetting> $settings
     */
    public function __construct(
        private Driver $wrappedDriver,
        private iterable $settings,
        private TransactionGuard $guard,
    ) {}

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        return new TenantTransactionConnection($this->wrappedDriver->connect($params), $this->settings, $this->guard);
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return $this->wrappedDriver->getDatabasePlatform($versionProvider);
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return $this->wrappedDriver->getExceptionConverter();
    }
}
